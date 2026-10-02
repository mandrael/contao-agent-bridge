<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentCliBundle\Command;

use Mandrael\ContaoAgentCliBundle\AgentException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Input\StreamableInputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * JSON-Umschlag für alle Agentenbefehle: {"status":"ok",...} oder {"status":"error","code","error","fields"}.
 * Exit-Codes: 0 ok, 1 intern, 2 Eingabe/Validierung, 3 verweigert, 4 Konflikt.
 */
abstract class AbstractAgentCommand extends Command
{
    /**
     * @return array<string, mixed>
     */
    abstract protected function handle(InputInterface $input): array;

    protected function addWriteOptions(): static
    {
        return $this
            ->addOption('operator', null, InputOption::VALUE_REQUIRED, 'Operator label, mapped to a backend user by contao_agent_cli.operators')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Validate and run the save path, then roll back');
    }

    final protected function execute(InputInterface $input, OutputInterface $output): int
    {
        // OUTPUT_RAW: JSON darf nicht als Konsolen-Markup (<info>…</info>) interpretiert werden.
        try {
            $output->writeln(self::json(['status' => 'ok'] + $this->handle($input)), OutputInterface::OUTPUT_RAW);

            return Command::SUCCESS;
        } catch (AgentException $e) {
            $output->writeln(self::json(['status' => 'error', 'code' => $e->errorCode, 'error' => $e->getMessage(), 'fields' => (object) $e->fields]), OutputInterface::OUTPUT_RAW);

            return $e->exitCode();
        } catch (\Throwable $e) {
            $output->writeln(self::json(['status' => 'error', 'code' => 'internal', 'error' => $e::class.': '.$e->getMessage(), 'fields' => (object) []]), OutputInterface::OUTPUT_RAW);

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
     * Werte kommen als JSON-Objekt über stdin (HTML und Mehrzeiliges ohne Shell-Quoting).
     *
     * @return array<string, mixed>
     */
    protected function readJson(InputInterface $input): array
    {
        $stream = ($input instanceof StreamableInputInterface ? $input->getStream() : null) ?? STDIN;

        if (stream_isatty($stream)) {
            throw new AgentException('invalid_input', 'Expected a JSON object on stdin.');
        }

        try {
            $data = json_decode((string) stream_get_contents($stream), true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new AgentException('invalid_input', 'Invalid JSON on stdin: '.$e->getMessage());
        }

        if (!\is_array($data) || array_is_list($data)) {
            throw new AgentException('invalid_input', 'Expected a JSON object on stdin.');
        }

        return $data;
    }

    private static function json(array $data): string
    {
        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    }
}
