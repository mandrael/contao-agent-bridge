<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Command;

use Mandrael\ContaoAgentBridgeBundle\AgentException;
use Mandrael\ContaoAgentBridgeBundle\Service\HttpRequestCounter;
use Mandrael\ContaoAgentBridgeBundle\Service\LogReader;
use Mandrael\ContaoAgentBridgeBundle\Service\MailCounter;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Input\StreamableInputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * JSON-Umschlag für alle Agentenbefehle: {"status":"ok",...} oder {"status":"error","code","error","fields"}.
 * Exit-Codes: 0 ok, 1 intern, 2 Eingabe/Validierung, 3 verweigert, 4 Konflikt.
 */
abstract class AbstractAgentCommand extends Command
{
    private MailCounter|null $mails = null;

    private HttpRequestCounter|null $http = null;

    private bool $writes = false;

    #[Required]
    public function setMailCounter(MailCounter $mails): void
    {
        $this->mails = $mails;
    }

    #[Required]
    public function setHttpRequestCounter(HttpRequestCounter|null $http = null): void
    {
        $this->http = $http;
    }

    /**
     * @return array<string, mixed>
     */
    abstract protected function handle(InputInterface $input): array;

    protected function addWriteOptions(bool $dryRun = true, bool $ifMatch = true): static
    {
        $this->writes = true;
        $this->addOption('operator', null, InputOption::VALUE_REQUIRED, 'Operator label, mapped to a backend user by agent_bridge.operators');

        if ($dryRun) {
            $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Validate through the save path without saving anything');
        }

        if ($ifMatch) {
            $this->addOption('if-match', null, InputOption::VALUE_REQUIRED, 'Only write if the record still has this fingerprint (from a previous result)');
        }

        return $this;
    }

    protected function addPositionOptions(): static
    {
        return $this
            ->addOption('into', null, InputOption::VALUE_REQUIRED, 'Parent record ID; the record is appended as last child')
            ->addOption('after', null, InputOption::VALUE_REQUIRED, 'Sibling record ID; the record is placed after it')
            ->addOption('before', null, InputOption::VALUE_REQUIRED, 'Sibling record ID; the record is placed before it')
            ->addOption('ptable', null, InputOption::VALUE_REQUIRED, 'Parent table for --into (tl_content: default tl_article)');
    }

    /**
     * @return array{into?: int, after?: int, before?: int}
     */
    protected function position(InputInterface $input): array
    {
        $position = [];

        foreach (['into', 'after', 'before'] as $name) {
            if (null !== $input->getOption($name)) {
                $value = (string) $input->getOption($name);

                if (!preg_match('/^[1-9][0-9]{0,9}$/', $value)) {
                    throw new AgentException('invalid_input', \sprintf('Option --%s must be a record ID.', $name));
                }

                $position[$name] = (int) $value;
            }
        }

        return $position;
    }

    protected function ptable(InputInterface $input): string|null
    {
        $ptable = $input->getOption('ptable');

        if (null !== $ptable && !preg_match('/^tl_[a-z0-9_]+$/', (string) $ptable)) {
            throw new AgentException('invalid_input', 'Option --ptable must be a table name.');
        }

        return null === $ptable ? null : (string) $ptable;
    }

    protected function ifMatch(InputInterface $input): string|null
    {
        $fingerprint = $input->getOption('if-match');

        if (null !== $fingerprint && !preg_match('/^[0-9a-f]{40}$/', (string) $fingerprint)) {
            throw new AgentException('invalid_input', 'Option --if-match must be a fingerprint from a previous result.');
        }

        return null === $fingerprint ? null : (string) $fingerprint;
    }

    protected function recordId(InputInterface $input, string $name = 'id'): int
    {
        return (int) $this->requireArgument($input, $name, '/^[1-9][0-9]{0,9}$/');
    }

    protected function table(InputInterface $input): string
    {
        return $this->requireArgument($input, 'table', '/^tl_[a-z0-9_]+$/');
    }

    final protected function execute(InputInterface $input, OutputInterface $output): int
    {
        // Schreibbefehle melden die ausgelösten Mails (auch bei Fehlern: sofort versendete holt kein Rollback zurück).
        // Ebenso die serverseitigen HTTP-Anfragen je Host (z. B. Geocoding im onsubmit_callback).
        $mails = fn (): array => $this->writes ? ($this->mails?->counts() ?? []) + ($this->http?->counts() ?? []) : [];

        // OUTPUT_RAW: JSON darf nicht als Konsolen-Markup (<info>…</info>) interpretiert werden.
        try {
            // Im Probelauf geht keine Mail hinaus, auch nicht eingereiht (fail-closed ohne Zähler).
            if ($this->writes && $input->hasOption('dry-run') && $input->getOption('dry-run')) {
                ($this->mails ?? throw new \LogicException('The mail counter is missing; a dry run could send mails.'))->block();
                ($this->http ?? throw new \LogicException('The HTTP request counter is missing; a dry run could send network requests.'))->block();
            }

            $result = $this->handle($input);

            // Ein Callback hat die verhinderte Anfrage abgefangen: das Ergebnis des Probelaufs ist nicht belastbar.
            if (0 < ($this->http?->refusedCount() ?? 0)) {
                $output->writeln(self::json(['status' => 'error', 'code' => 'dry_run_network', 'error' => 'The dry run blocked a network request that a callback caught; its result is not reliable. The real write would send the request (see http_blocked).', 'fields' => (object) []] + $mails()), OutputInterface::OUTPUT_RAW);

                return 2;
            }

            $output->writeln(self::json(['status' => 'ok'] + $result + $mails()), OutputInterface::OUTPUT_RAW);

            return Command::SUCCESS;
        } catch (AgentException $e) {
            // Datenbankmeldungen über Unique-Verletzungen nennen den Wert (auch über Contao-Meldungen weitergereicht).
            $fields = array_map(LogReader::withoutDuplicateValue(...), $e->fields);
            $output->writeln(self::json(['status' => 'error', 'code' => $e->errorCode, 'error' => LogReader::withoutDuplicateValue($e->getMessage()), 'fields' => (object) $fields] + $mails()), OutputInterface::OUTPUT_RAW);

            return $e->exitCode();
        } catch (\Throwable $e) {
            // Probelauf, der eine Netzanfrage brauchte (z. B. ein Callback ruft einen Dienst): Befund statt interner Fehler.
            if (null !== $this->http && $this->http->isRefusal($e)) {
                $output->writeln(self::json(['status' => 'error', 'code' => 'dry_run_network', 'error' => 'The dry run stopped at a network request, which a dry run never sends; the real write would send it (see http_blocked). '.LogReader::withoutDuplicateValue($e->getMessage()), 'fields' => (object) []] + $mails()), OutputInterface::OUTPUT_RAW);

                return 2;
            }

            $output->writeln(self::json(['status' => 'error', 'code' => 'internal', 'error' => $e::class.': '.LogReader::withoutDuplicateValue($e->getMessage()), 'fields' => (object) []] + $mails()), OutputInterface::OUTPUT_RAW);

            return Command::FAILURE;
        }
    }

    /**
     * Pflichtargumente selbst prüfen (statt InputArgument::REQUIRED), damit auch dieser Fehler als JSON kommt.
     */
    protected function requireArgument(InputInterface $input, string $name, string $pattern = '/^.+$/'): string
    {
        $value = (string) $input->getArgument($name);

        if (!preg_match($pattern, $value)) {
            throw new AgentException('invalid_input', \sprintf('Argument "%s" is missing or invalid.', $name));
        }

        return $value;
    }

    protected function operator(InputInterface $input): string
    {
        $operator = (string) $input->getOption('operator');

        if ('' === $operator) {
            throw new AgentException('invalid_input', 'Option --operator is required.');
        }

        return $operator;
    }

    /**
     * Lesebefehle für Dateien: ohne Operator wie bisher ohne Benutzerkontext, mit Operator gelten dessen Rechte.
     */
    protected function addOptionalOperator(): static
    {
        return $this->addOption('operator', null, InputOption::VALUE_REQUIRED, 'Operator label; without it files are read without user rights');
    }

    protected function optionalOperator(InputInterface $input): string|null
    {
        $operator = $input->getOption('operator');

        return null === $operator ? null : $this->operator($input);
    }

    /**
     * Werte kommen als JSON-Objekt über stdin (HTML und Mehrzeiliges ohne Shell-Quoting).
     *
     * @return array<string, mixed>
     */
    /**
     * @param bool $markEmptyObjects Werte, die ein leeres JSON-Objekt sind ({}), auf oberster Ebene als stdClass statt [] (sonst
     *                               nicht von einer leeren Liste zu unterscheiden; RecordWriter::withoutEmptyObjects())
     */
    protected function readJson(InputInterface $input, bool $markEmptyObjects = false): array
    {
        $stream = ($input instanceof StreamableInputInterface ? $input->getStream() : null) ?? STDIN;

        if (stream_isatty($stream)) {
            throw new AgentException('invalid_input', 'Expected a JSON object on stdin.');
        }

        $raw = (string) stream_get_contents($stream);

        try {
            $data = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new AgentException('invalid_input', 'Invalid JSON on stdin: '.$e->getMessage());
        }

        if (!\is_array($data) || array_is_list($data)) {
            throw new AgentException('invalid_input', 'Expected a JSON object on stdin.');
        }

        if ($markEmptyObjects) {
            foreach (get_object_vars(json_decode($raw, false, 64, JSON_THROW_ON_ERROR)) as $key => $value) {
                if ($value instanceof \stdClass && [] === get_object_vars($value)) {
                    $data[$key] = new \stdClass();
                }
            }
        }

        return $data;
    }

    private static function json(array $data): string
    {
        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    }
}
