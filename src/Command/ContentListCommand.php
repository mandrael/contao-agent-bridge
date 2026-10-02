<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentCliBundle\Command;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Listet die Inhaltselemente einer Seite (Artikel für Artikel) mit Textauszug. Nur lesend.
 */
class ContentListCommand extends Command
{
    protected static $defaultName = 'contao:agent:content:list';

    public function __construct(private readonly Connection $connection)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setName(self::$defaultName)
            ->setDescription('Lists the content elements of a page as JSON.')
            ->addOption('page', null, InputOption::VALUE_REQUIRED, 'Page ID or alias')
            ->addOption('excerpt', null, InputOption::VALUE_REQUIRED, 'Excerpt length in characters', '200');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $ref = (string) $input->getOption('page');
        $len = (int) $input->getOption('excerpt');

        if ('' === $ref) {
            return $this->error($output, 'Option --page is required.');
        }

        $pages = ctype_digit($ref)
            ? $this->connection->fetchAllAssociative('SELECT id, pid, alias, title FROM tl_page WHERE id = ?', [(int) $ref])
            : $this->connection->fetchAllAssociative('SELECT id, pid, alias, title FROM tl_page WHERE alias = ?', [$ref]);

        if (1 !== \count($pages)) {
            return $this->error($output, [] === $pages ? 'Page not found.' : 'Alias is ambiguous.', ['candidates' => array_map('intval', array_column($pages, 'id'))]);
        }

        $articles = $this->connection->fetchAllAssociative('SELECT id, title, inColumn FROM tl_article WHERE pid = ? ORDER BY sorting', [$pages[0]['id']]);
        $ids = array_map('intval', array_column($articles, 'id'));

        // Leerer ptable bedeutet in Altdaten (Contao 4.13) ebenfalls tl_article.
        $rows = [] === $ids ? [] : $this->connection->fetchAllAssociative(
            "SELECT id, pid, type, invisible, headline, text FROM tl_content WHERE pid IN (?) AND ptable IN ('tl_article', '') ORDER BY sorting",
            [$ids],
            [ArrayParameterType::INTEGER],
        );

        $out = [];

        foreach ($articles as $article) {
            $out[$article['id']] = [
                'id' => (int) $article['id'],
                'title' => $article['title'],
                'column' => $article['inColumn'],
                'elements' => [],
            ];
        }

        foreach ($rows as $row) {
            $headline = @unserialize((string) $row['headline'], ['allowed_classes' => false]);

            $out[$row['pid']]['elements'][] = [
                'id' => (int) $row['id'],
                'type' => $row['type'],
                'invisible' => (bool) $row['invisible'],
                'headline' => \is_array($headline) ? ($headline['value'] ?? '') : (string) $row['headline'],
                'excerpt' => self::excerpt($row['text'], $len),
            ];
        }

        $page = $pages[0];

        $output->writeln(json_encode([
            'status' => 'ok',
            'page' => ['id' => (int) $page['id'], 'pid' => (int) $page['pid'], 'alias' => $page['alias'], 'title' => $page['title']],
            'articles' => array_values($out),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        return Command::SUCCESS;
    }

    public static function excerpt(?string $html, int $len): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string) $html), ENT_QUOTES | ENT_HTML5, 'UTF-8')));

        return mb_strlen($text) > $len ? mb_substr($text, 0, $len).'…' : $text;
    }

    /**
     * @param array<string, mixed> $extra
     */
    private function error(OutputInterface $output, string $message, array $extra = []): int
    {
        $output->writeln(json_encode(['status' => 'error', 'error' => $message] + $extra, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        return Command::FAILURE;
    }
}
