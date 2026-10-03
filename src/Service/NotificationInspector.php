<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Service;

use Contao\Controller;
use Contao\StringUtil;
use Contao\System;
use Doctrine\DBAL\Connection;
use Mandrael\ContaoAgentBridgeBundle\AgentException;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Terminal42\NotificationCenterBundle\Config\ConfigLoader;
use Terminal42\NotificationCenterBundle\Event\GetNotificationTypeForModuleConfigEvent;
use Terminal42\NotificationCenterBundle\Exception\InvalidNotificationTypeException;
use Terminal42\NotificationCenterBundle\NotificationCenter;
use Terminal42\NotificationCenterBundle\Token\Definition\FileTokenDefinition;
use Terminal42\NotificationCenterBundle\Token\Definition\TokenDefinitionInterface;
use Terminal42\NotificationCenterBundle\Token\TokenContext;

/**
 * Lesende Sicht auf Benachrichtigungen (terminal42/notification_center 2): Kette, Verwender, Tokens und Prüfung ohne
 * Versand. Nur registriert, wenn das Notification Center installiert ist (MandraelContaoAgentBridgeExtension).
 * Rechte: Modul nc_notifications; Verwender im Detail nur aus Tabellen, die der Operator sehen darf, sonst Anzahlen.
 */
class NotificationInspector
{
    // Wie Contaos SimpleTokenParser (##token##); Bedingungen {if …} prüft die Bridge nicht.
    private const TOKEN_PATTERN = '/##([^#=!<>\s][^=!<>\s]*?)##/';

    // Platzhalter, deren Rest ein Formularfeld ist (ProcessFormDataListener: form_<name>, formlabel_<name>).
    private const FORM_PLACEHOLDERS = ['form_*', 'formlabel_*'];

    // Ohne --with-text nur diese Spalten der Sprache (keine Adressen, kein Betreff, kein Text).
    private const LANGUAGE_SUMMARY = ['id', 'language', 'fallback', 'email_mode'];

    // Erwarteter Typ für Verwender ohne Modul-Ereignis (inspiredminds/contao-event-registration:
    // WaitingListAdvancementNotificationOptionsCallbackListener.php:24, NotificationTypes::WAITING_LIST_ADVANCEMENT).
    private const EXPECTED_TYPES = [
        'tl_calendar_events.reg_waitingListAdvancementNotification' => 'event_registration_waiting_list_advancement',
    ];

    public function __construct(
        private readonly Connection $connection,
        private readonly NotificationCenter $notificationCenter,
        private readonly ConfigLoader $configLoader,
        private readonly EventDispatcherInterface $dispatcher,
        private readonly FileAccess $access,
        private readonly NotificationUsages $usages,
        private readonly RecordReader $reader,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function show(int $id, string $operator, bool $withText): array
    {
        $this->enter($operator);
        $notification = $this->notification($id) ?? throw new AgentException('not_found', \sprintf('Notification %d does not exist.', $id));
        $type = (string) $notification['type'];
        $messages = [];

        foreach ($this->messages($id) as $message) {
            $gateway = $this->connection->fetchAssociative('SELECT id, title, type FROM tl_nc_gateway WHERE id = ?', [(int) $message['gateway']]);
            $languages = [];

            foreach ($this->languages((int) $message['id']) as $language) {
                $decoded = $this->reader->decodeRow('tl_nc_language', $language);
                $languages[] = $withText ? $decoded : array_intersect_key($decoded, array_flip(self::LANGUAGE_SUMMARY)) + ['recipients_set' => '' !== trim((string) $language['recipients'])];
            }

            $messages[] = [
                'id' => (int) $message['id'],
                'title' => (string) $message['title'],
                'published' => (bool) $message['published'],
                'start' => '' === (string) $message['start'] ? null : (int) $message['start'],
                'stop' => '' === (string) $message['stop'] ? null : (int) $message['stop'],
                'active' => $this->isActive($message),
                // Gateway-Details nur mit Recht auf tl_nc_gateway (Modul nc_gateways), sonst nur die ID.
                'gateway' => match (true) {
                    false === $gateway => null,
                    $this->access->canSeeTable('tl_nc_gateway') => ['id' => (int) $gateway['id'], 'title' => (string) $gateway['title'], 'type' => (string) $gateway['type']],
                    default => ['id' => (int) $gateway['id']],
                },
                'languages' => $languages,
            ];
        }

        [$usages, $counts] = $this->split($this->usages->references($id));
        $tokens = [];

        if ($this->typeExists($type)) {
            $forms = $this->formTokens($id, true);

            foreach (TokenContext::cases() as $context) {
                $names = array_map(static fn (TokenDefinitionInterface $definition): string => $definition->getTokenName(), $this->definitions($type, $context->value) ?? []);

                // Konkrete Formular-Tokens dort, wo der Platzhalter erlaubt ist; für Adressen nur E-Mail-Felder.
                if (null !== $forms && \in_array('form_*', $names, true)) {
                    array_push($names, ...array_keys('email' === $context->value ? array_filter($forms) : $forms));
                }

                $tokens[$context->value] = array_values(array_unique($names));
            }
        }

        return [
            'id' => $id,
            'title' => (string) $notification['title'],
            'type' => $type,
            'type_known' => $this->typeExists($type),
            'messages' => $messages,
            'usages' => array_map(fn (array $usage): array => $usage + ['title' => $this->title($usage['table'], $usage['id']), 'expects' => $this->expectedType($usage)], $usages),
            // Verwender in Tabellen, deren Modul der Operator nicht öffnen darf: nur die Anzahl.
            'counts' => (object) $counts,
            // Je Feldkontext (nc_context): email = Empfänger/Absender-Adressen, text = Betreff/Text, html, file = Anhänge.
            'tokens' => (object) $tokens,
        ];
    }

    /**
     * Prüfung ohne Versand; Befunde ändern den Exit-Code nicht.
     *
     * @return array<string, mixed>
     */
    public function check(int|null $id, string $operator): array
    {
        $this->enter($operator);
        $all = $this->usages->all();
        $known = array_map('intval', $this->connection->fetchFirstColumn('SELECT id FROM tl_nc_notification ORDER BY id'));
        $existing = $known;

        if (null !== $id) {
            $all = array_values(array_filter($all, static fn (array $usage): bool => $usage['notification'] === $id));

            if (!\in_array($id, $known, true) && [] === $all) {
                throw new AgentException('not_found', \sprintf('Notification %d does not exist and nothing refers to it.', $id));
            }

            $existing = array_values(array_intersect($known, [$id]));
        }

        $findings = [];

        foreach ($existing as $notification) {
            array_push($findings, ...$this->checkNotification($notification, array_values(array_filter($all, static fn (array $usage): bool => $usage['notification'] === $notification))));
        }

        // Hängende Verweise: zeigen auf eine Benachrichtigung, die es nicht gibt (z. B. nach record:delete --force).
        $dangling = array_values(array_filter($all, static fn (array $usage): bool => !\in_array($usage['notification'], $known, true)));
        array_push($findings, ...$this->usageFindings('dangling_reference', $dangling));

        return ['notification' => $id, 'checked' => \count($existing), 'count' => \count($findings), 'findings' => $findings];
    }

    /**
     * @param list<array{table: string, id: int, field: string, notification: int}> $usages
     *
     * @return list<array<string, mixed>>
     */
    private function checkNotification(int $id, array $usages): array
    {
        $notification = (array) $this->notification($id);
        $type = (string) $notification['type'];
        $findings = [];
        $known = $this->typeExists($type);

        if (!$known) {
            $findings[] = ['code' => 'unknown_type', 'notification' => $id, 'type' => $type, 'detail' => 'No installed extension provides this notification type; it cannot be sent.'];
        }

        $forms = 'core_form' === $type ? $this->formTokens($id, false) : null;
        $active = 0;

        foreach ($this->messages($id) as $message) {
            $mid = (int) $message['id'];

            if (!$message['published']) {
                $findings[] = ['code' => 'message_unpublished', 'notification' => $id, 'message' => $mid];
            } elseif (!$this->isActive($message)) {
                $findings[] = ['code' => 'message_outside_period', 'notification' => $id, 'message' => $mid, 'start' => (string) $message['start'], 'stop' => (string) $message['stop']];
            } else {
                ++$active;
            }

            if (false === $this->connection->fetchOne('SELECT id FROM tl_nc_gateway WHERE id = ?', [(int) $message['gateway']])) {
                $findings[] = ['code' => 'gateway_missing', 'notification' => $id, 'message' => $mid, 'gateway' => (int) $message['gateway']];
            }

            $languages = $this->languages($mid);

            if ([] === $languages) {
                $findings[] = ['code' => 'message_without_language', 'notification' => $id, 'message' => $mid];
            } elseif ([] === array_filter(array_column($languages, 'fallback'))) {
                $findings[] = ['code' => 'message_without_fallback', 'notification' => $id, 'message' => $mid];
            }

            foreach ($languages as $language) {
                $lid = (int) $language['id'];

                if ('' === trim((string) $language['recipients'])) {
                    $findings[] = ['code' => 'language_without_recipients', 'notification' => $id, 'message' => $mid, 'language' => $lid];
                }

                if ($known) {
                    array_push($findings, ...$this->checkTokens($type, $language, $forms, ['notification' => $id, 'message' => $mid, 'language' => $lid]));
                }
            }
        }

        if (0 === $active) {
            $findings[] = ['code' => 'no_active_message', 'notification' => $id, 'used' => \count($usages), 'detail' => 'Nothing is sent: no published message within its period.'];
        }

        $mismatch = array_values(array_filter($usages, fn (array $usage): bool => null !== ($expected = $this->expectedType($usage)) && $expected !== $type));
        array_push($findings, ...$this->usageFindings('type_mismatch', $mismatch, ['actual' => $type]));

        return $findings;
    }

    /**
     * Tokens je Feld mit nc_context: unknown = keine Definition des Typs passt im Feldkontext; unverified = nur ein
     * Platzhalter passt (form_* bei core_form ohne verknüpftes Formular, reg_*, event_*, formconfig_* …).
     *
     * @param array<string, mixed>   $language
     * @param array<string, bool>|null $forms   form_<feld> => E-Mail-Feld (nur core_form mit Formular)
     * @param array<string, int>     $where
     *
     * @return list<array<string, mixed>>
     */
    private function checkTokens(string $type, array $language, array|null $forms, array $where): array
    {
        $findings = [];

        foreach ($GLOBALS['TL_DCA']['tl_nc_language']['fields'] ?? [] as $field => $config) {
            $context = $config['nc_context'] ?? null;
            $context = $context instanceof \BackedEnum ? (string) $context->value : (string) $context;

            if ('' === $context || !\is_string($language[$field] ?? null) || '' === $language[$field]) {
                continue;
            }

            preg_match_all(self::TOKEN_PATTERN, StringUtil::decodeEntities($language[$field]), $matches);

            foreach (array_unique($matches[1]) as $token) {
                [$level, $detail] = $this->classify($token, $this->definitions($type, $context) ?? [], $forms, $context);

                if (null === $level) {
                    continue;
                }

                if ('unknown' === $level && 'unknown' !== $this->classify($token, $this->definitions($type, '') ?? [], $forms, '')[0]) {
                    $detail = \sprintf('Token exists for this type but not in the %s context of this field.', $context);
                }

                $findings[] = ['code' => $level.'_token'] + $where + ['field' => $field, 'token' => $token] + (null === $detail ? [] : ['detail' => $detail]);
            }
        }

        return $findings;
    }

    /**
     * @param list<TokenDefinitionInterface> $definitions
     * @param array<string, bool>|null       $forms form_<feld> => E-Mail-Feld
     *
     * @return array{'unknown'|'unverified'|null, string|null} Stufe und Hinweis
     */
    private function classify(string $token, array $definitions, array|null $forms, string $context): array
    {
        $placeholders = [];

        foreach ($definitions as $definition) {
            $name = $definition->getTokenName();

            if (!str_ends_with($name, '_*') && $name === $token) {
                return [null, null];
            }

            if (str_ends_with($name, '_*') && $definition->matches($token, '')) {
                $placeholders[] = $name;
            }
        }

        if ([] === $placeholders) {
            return ['unknown', null];
        }

        // Nur Formular-Platzhalter und ein verknüpftes Formular: gegen dessen Feldnamen prüfbar.
        if (null !== $forms && [] === array_diff($placeholders, self::FORM_PLACEHOLDERS)) {
            $name = (string) preg_replace('/^form(label)?_/', 'form_', $token);

            return match (true) {
                !isset($forms[$name]) => ['unknown', 'No field of the linked forms has this name (hooks may add further keys).'],
                // Planprüfung: ein Text-Token in Adressfeldern ergibt beim Versand keine gültige Adresse.
                'email' === $context && (!$forms[$name] || $name !== $token) => ['unverified', 'The form field is not an e-mail field (rgxp email); its value may not be an address.'],
                default => [null, null],
            };
        }

        return ['unverified', null];
    }

    /**
     * form_<name> aller Felder der Formulare, die die Benachrichtigung verwenden (=> E-Mail-Feld ja/nein); null ohne
     * verknüpftes Formular.
     *
     * @return array<string, bool>|null
     */
    private function formTokens(int $id, bool $visibleOnly): array|null
    {
        if ($visibleOnly && !$this->access->canSeeTable('tl_form')) {
            return null;
        }

        $forms = array_column(array_filter($this->usages->references($id), static fn (array $usage): bool => 'tl_form' === $usage['table']), 'id');

        if ([] === $forms) {
            return null;
        }

        $tokens = [];

        foreach ($this->connection->fetchAllAssociative('SELECT name, rgxp FROM tl_form_field WHERE pid IN ('.implode(',', array_map('intval', $forms)).") AND name <> '' ORDER BY name") as $field) {
            $tokens['form_'.$field['name']] = ($tokens['form_'.$field['name']] ?? false) || \in_array($field['rgxp'], ['email', 'friendly'], true);
        }

        return $tokens;
    }

    /**
     * @return list<TokenDefinitionInterface>|null null bei unbekanntem Typ
     */
    private function definitions(string $type, string $context): array|null
    {
        try {
            $definitions = array_values($this->notificationCenter->getTokenDefinitionsForNotificationType($type, $context));
        } catch (InvalidNotificationTypeException) {
            return null;
        }

        // Anhänge: nur Datei-Tokens. Das Notification Center lässt hier jede Anything-Definition zu (form_*, reg_* …),
        // Anhänge entstehen aber nur aus Datei-Werten (file_* der Formular-Uploads, Bulky Items).
        if (TokenContext::File->value === $context) {
            $definitions = array_values(array_filter($definitions, static fn (TokenDefinitionInterface $definition): bool => $definition instanceof FileTokenDefinition || str_starts_with($definition->getTokenName(), 'file_')));
        }

        return $definitions;
    }

    private function typeExists(string $type): bool
    {
        return null !== $this->definitions($type, '');
    }

    /**
     * Typ, den der Verwender erwartet: Formular core_form, NC-Module laut Notification Center (auch Erweiterungen),
     * sonst unbekannt (null, keine Prüfung).
     *
     * @param array{table: string, id: int, field: string} $usage
     */
    private function expectedType(array $usage): string|null
    {
        if ('tl_form' === $usage['table'] && 'nc_notification' === $usage['field']) {
            return 'core_form';
        }

        if (isset(self::EXPECTED_TYPES[$usage['table'].'.'.$usage['field']])) {
            return self::EXPECTED_TYPES[$usage['table'].'.'.$usage['field']];
        }

        if ('tl_module' !== $usage['table'] || null === ($module = $this->configLoader->loadModule($usage['id']))) {
            return null;
        }

        $event = new GetNotificationTypeForModuleConfigEvent($module, $usage['field']);
        $this->dispatcher->dispatch($event);

        return $event->getNotificationType();
    }

    /**
     * Details nur aus Tabellen, die der Operator sehen darf; sonst je Tabelle eine Anzahl.
     *
     * @param list<array{table: string, id: int, field: string, notification: int}> $usages
     *
     * @return array{list<array{table: string, id: int, field: string, notification: int}>, array<string, int>}
     */
    private function split(array $usages): array
    {
        $details = [];
        $counts = [];

        foreach ($usages as $usage) {
            if ($this->access->canSeeTable($usage['table'])) {
                $details[] = $usage;
            } else {
                $counts[$usage['table']] = ($counts[$usage['table']] ?? 0) + 1;
            }
        }

        return [$details, $counts];
    }

    /**
     * @param list<array{table: string, id: int, field: string, notification: int}> $usages
     * @param array<string, mixed>                                                   $extra
     *
     * @return list<array<string, mixed>>
     */
    private function usageFindings(string $code, array $usages, array $extra = []): array
    {
        [$details, $counts] = $this->split($usages);
        $findings = [];

        foreach ($details as $usage) {
            $findings[] = ['code' => $code] + $usage + ['expects' => $this->expectedType($usage)] + $extra;
        }

        foreach ($counts as $table => $count) {
            $findings[] = ['code' => $code, 'table' => $table, 'count' => $count] + $extra;
        }

        return $findings;
    }

    private function enter(string $operator): void
    {
        $this->access->enter($operator, 'nc_notifications', 'tl_nc_notification');
        System::loadLanguageFile('default');
        Controller::loadDataContainer('tl_nc_language');
    }

    /**
     * @return array<string, mixed>|null
     */
    private function notification(int $id): array|null
    {
        return $this->connection->fetchAssociative('SELECT id, title, type FROM tl_nc_notification WHERE id = ?', [$id]) ?: null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function messages(int $notification): array
    {
        return $this->connection->fetchAllAssociative('SELECT * FROM tl_nc_message WHERE pid = ? ORDER BY sorting, id', [$notification]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function languages(int $message): array
    {
        return $this->connection->fetchAllAssociative('SELECT * FROM tl_nc_language WHERE pid = ? ORDER BY id', [$message]);
    }

    /**
     * @param array<string, mixed> $message
     */
    private function isActive(array $message): bool
    {
        $now = time();

        return (bool) $message['published'] && ('' === (string) $message['start'] || (int) $message['start'] <= $now) && ('' === (string) $message['stop'] || (int) $message['stop'] > $now);
    }

    private function title(string $table, int $id): string|null
    {
        foreach (['title', 'name', 'headline'] as $column) {
            if (isset($GLOBALS['TL_DCA'][$table]['fields'][$column])) {
                $value = $this->connection->fetchOne('SELECT '.$this->connection->quoteIdentifier($column).' FROM '.$this->connection->quoteIdentifier($table).' WHERE id = ?', [$id]);

                return false === $value ? null : (string) $value;
            }
        }

        return null;
    }
}
