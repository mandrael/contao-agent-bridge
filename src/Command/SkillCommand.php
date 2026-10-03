<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Command;

use Composer\InstalledVersions;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Anleitung für Agenten (SKILL.md/SKILL.en.md) des installierten Bundles. Anders als die Datenbefehle liefert der Befehl
 * Klartext statt JSON-Umschlag: Agenten lesen ihn als Anleitung, und ein JSON-String mit \n-Escapes wäre schlechter lesbar.
 * Die Kopfzeile nennt Bundle- und Contao-Version; `--format=json` gibt dasselbe als Umschlag aus. Die Datei kommt aus
 * dem Paketverzeichnis, es gibt kein Pfad-Argument.
 */
#[AsCommand('agent:skill', 'Prints the agent guide (SKILL) that belongs to the installed bundle version (read only).')]
class SkillCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addOption('lang', null, InputOption::VALUE_REQUIRED, 'Language: de (default) or en', 'de')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'text (default) or json (the usual envelope)', 'text');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $lang = (string) $input->getOption('lang');
        $format = (string) $input->getOption('format');
        $file = \dirname(__DIR__, 2).('en' === $lang ? '/SKILL.en.md' : '/SKILL.md');

        $message = match (true) {
            !\in_array($lang, ['de', 'en'], true) || !\in_array($format, ['text', 'json'], true) => 'Options: --lang=de|en, --format=text|json.',
            !is_file($file) => 'The guide file is missing in the installed package.',
            default => null,
        };

        if (null !== $message) {
            $output->writeln(json_encode(['status' => 'error', 'code' => 'invalid_input', 'error' => $message, 'fields' => (object) []], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);

            return 2;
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
}
