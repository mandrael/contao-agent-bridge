<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\EventListener;

use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Macht fremde Agenten auf die Bridge aufmerksam: eine Zeile auf stderr nach Befehlen, die ein Agent nach einer Änderung am
 * Inhalt aufruft (Cache leeren, `about`) und nach schreibendem SQL über die Konsole. stdout und Exit-Code bleiben unberührt;
 * nur bei Exit 0, nie unter `-q`, nie innerhalb von Composer-Skripten (dort reicht `contao:setup` stderr auf stdout durch).
 * Der Schalter kommt per Konstruktor: nach `cache:clear` läuft der Listener aus dem alten Container.
 */
#[AsEventListener(ConsoleEvents::TERMINATE)]
class ConsoleHintListener
{
    public const GUIDE = 'vendor/bin/contao-console agent:skill';

    private const COMMANDS = ['cache:clear', 'cache:warmup', 'fos:httpcache:clear', 'contao:automator', 'about'];
    private const SQL_COMMANDS = ['dbal:run-sql', 'doctrine:query:sql'];

    public function __construct(private readonly bool $enabled)
    {
    }

    public function __invoke(ConsoleTerminateEvent $event): void
    {
        $output = $event->getOutput();

        if (!$this->enabled || 0 !== $event->getExitCode() || !$output instanceof ConsoleOutputInterface || '' !== (string) getenv('COMPOSER_BINARY') || '' !== (string) getenv('COMPOSER_DEV_MODE')) {
            return;
        }

        $name = $event->getCommand()?->getName();
        $input = $event->getInput();

        if (\in_array($name, self::SQL_COMMANDS, true)) {
            $connection = $input->hasOption('connection') ? $input->getOption('connection') : null;
            $sql = $input->hasArgument('sql') ? $input->getArgument('sql') : null;

            if ((null !== $connection && 'default' !== $connection) || !\is_string($sql) || !self::isContaoWrite($sql)) {
                return;
            }

            $text = 'Direct SQL on tl_* tables bypasses versions, undo, log and cache invalidation.';
        } elseif (\in_array($name, self::COMMANDS, true)) {
            $text = 'Changing content? Use the agent:* console commands (versions, undo, rights, cache), not SQL or file edits.';
        } else {
            return;
        }

        $output->getErrorOutput()->writeln(\sprintf('[contao-agent-bridge] AI agents: %s Guide: %s', $text, self::GUIDE), OutputInterface::VERBOSITY_NORMAL);
    }

    /**
     * Heuristik, kein SQL-Parser: ein Statement (an `;` getrennt, ohne Kommentare) beginnt mit einem ändernden Schlüsselwort und
     * nennt eine `tl_`-Tabelle. Ein Literal mit `tl_` kostet nur eine Zeile zu viel; Kommentare in Literalen werden mit entfernt.
     */
    public static function isContaoWrite(string $sql): bool
    {
        $sql = (string) preg_replace(['~/\*.*?\*/~s', '~(--|#)[^\n]*~'], ' ', $sql);

        foreach (explode(';', $sql) as $statement) {
            if (1 === preg_match('/^\s*(INSERT|UPDATE|DELETE|REPLACE|TRUNCATE|ALTER|DROP)\b/i', $statement) && 1 === preg_match('/\btl_\w+/i', $statement)) {
                return true;
            }
        }

        return false;
    }
}
