<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Command;

use Composer\InstalledVersions;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Anleitung für Agenten (SKILL.md/SKILL.en.md) des installierten Bundles. Anders als die Datenbefehle liefert der Befehl
 * Klartext statt JSON-Umschlag: Agenten lesen ihn als Anleitung, und ein JSON-String mit \n-Escapes wäre schlechter lesbar.
 * Die Kopfzeile nennt Bundle- und Contao-Version; `--format=json` gibt dasselbe als Umschlag aus. Die Datei kommt aus
 * dem Paketverzeichnis, es gibt kein Pfad-Argument. `--snippet` gibt einen Absatz zum Eintragen in die CLAUDE.md/AGENTS.md des
 * Agenten aus (Projektpfad, PHP-Binary, nur Operator-Etiketten); die Bridge schreibt diese Dateien nie selbst.
 */
#[AsCommand('agent:skill', 'START HERE: guide for AI agents on how to read and change this Contao installation (read only).')]
class SkillCommand extends Command
{
    /**
     * @param array<string, string> $operators Operator-Etikett => Benutzername (agent_bridge.operators); ausgegeben werden nur die Etiketten
     */
    public function __construct(private readonly string $projectDir = '', private readonly array $operators = [])
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('lang', null, InputOption::VALUE_REQUIRED, 'Language: de (default) or en', 'de')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'text (default) or json (the usual envelope)', 'text')
            ->addOption('snippet', null, InputOption::VALUE_NONE, 'Print a paragraph for the CLAUDE.md/AGENTS.md of the agent (path, PHP binary, operator labels) instead of the guide');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $lang = (string) $input->getOption('lang');
        $format = (string) $input->getOption('format');
        $file = \dirname(__DIR__, 2).('en' === $lang ? '/SKILL.en.md' : '/SKILL.md');

        $message = match (true) {
            !\in_array($lang, ['de', 'en'], true) || !\in_array($format, ['text', 'json'], true) => 'Options: --lang=de|en, --format=text|json.',
            !$input->getOption('snippet') && !is_file($file) => 'The guide file is missing in the installed package.',
            default => null,
        };

        if (null !== $message) {
            $output->writeln(json_encode(['status' => 'error', 'code' => 'invalid_input', 'error' => $message, 'fields' => (object) []], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);

            return 2;
        }

        if ($input->getOption('snippet')) {
            return $this->snippet($output, $lang, 'json' === $format);
        }

        $bundle = (string) InstalledVersions::getPrettyVersion('mandrael/contao-agent-bridge');
        $contao = (string) InstalledVersions::getPrettyVersion('contao/core-bundle');
        $skill = (string) file_get_contents($file);

        $output->writeln(
            'json' === $format
                ? json_encode(['status' => 'ok', 'bundle_version' => $bundle, 'contao_version' => $contao, 'lang' => $lang, 'skill' => $skill], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
                : \sprintf("contao-agent-bridge %s | Contao %s | %s\n\n%s", $bundle, $contao, $lang, rtrim($skill)),
            OutputInterface::OUTPUT_RAW,
        );

        return Command::SUCCESS;
    }

    private function snippet(OutputInterface $output, string $lang, bool $json): int
    {
        $de = 'de' === $lang;
        $labels = array_keys($this->operators);
        $call = \sprintf('cd %s && %s vendor/bin/contao-console', escapeshellarg($this->projectDir), escapeshellarg(PHP_BINARY));
        $operators = [] === $labels ? ($de ? 'noch keine (agent_bridge.operators ist leer: Administrator fragen)' : 'none yet (agent_bridge.operators is empty: ask the administrator)') : implode(', ', $labels);
        $targets = ['~/.claude/CLAUDE.md', '~/.codex/AGENTS.md', 'AGENTS.md'];
        $snippet = $de
            ? \sprintf("## Contao (contao-agent-bridge)\n\nInhalte dieser Contao-Installation nie per SQL, PHP-Skript oder Dateiänderung ändern, sondern mit den Konsolenbefehlen `agent:*`. Das erhält Versionen, Wiederherstellung, Rechte und Cache-Invalidierung.\n\n- Zuerst die Anleitung lesen: `%s agent:skill`\n- Aufruf: `%s agent:<befehl> …`, Schreiben mit `--operator=<etikett>`\n- Operator-Etiketten: %s\n- Fehlt ein Befehl: melden, nicht umgehen.\n", $call, $call, $operators)
            : \sprintf("## Contao (contao-agent-bridge)\n\nNever change content of this Contao installation with SQL, PHP scripts or file edits; use the `agent:*` console commands. They keep versions, undo, rights and cache invalidation.\n\n- Read the guide first: `%s agent:skill`\n- Call: `%s agent:<command> …`, write with `--operator=<label>`\n- Operator labels: %s\n- If a command is missing: report it, do not work around it.\n", $call, $call, $operators);

        if ($json) {
            $output->writeln(json_encode(['status' => 'ok', 'lang' => $lang, 'project_dir' => $this->projectDir, 'php_binary' => PHP_BINARY, 'operators' => $labels, 'targets' => $targets, 'snippet' => $snippet], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);

            return Command::SUCCESS;
        }

        // Hinweis zum Ziel auf stderr, damit stdout nur den kopierbaren Absatz enthält.
        if ($output instanceof ConsoleOutputInterface) {
            $output->getErrorOutput()->writeln($de ? 'Eintragen in: ~/.claude/CLAUDE.md oder ~/.codex/AGENTS.md (Agent auf dem Server), sonst AGENTS.md/CLAUDE.md des Projekts; per SSH in doppelten Anführungszeichen: `ssh <host> "<aufruf>"` (die einfachen Anführungszeichen des Pfads bleiben so erhalten).' : 'Add to: ~/.claude/CLAUDE.md or ~/.codex/AGENTS.md (agent on the server), otherwise the AGENTS.md/CLAUDE.md of the project; over SSH in double quotes: `ssh <host> "<call>"` (keeps the single quotes around the path).');
        }

        $output->write($snippet, false, OutputInterface::OUTPUT_RAW);

        return Command::SUCCESS;
    }
}
