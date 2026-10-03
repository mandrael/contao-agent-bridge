<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Tests\Integration;

/**
 * N1: agent:nc:show, agent:nc:check, Löschschutz für verwendete Benachrichtigungen, side_effects bei tl_nc_language.fallback
 * und tl_nc_gateway nur lesbar. Braucht die Booking-Testdaten (tests/live/booking-testdaten.sh): Formular „Anmeldung Test“,
 * Bestätigungs- und Stornomodul, Termin B mit Nachrück-Benachrichtigung. Nachweise per SELECT; keine Mail bei allen
 * Pflegeschritten (Mailpit-Zähler und tl_message_queue unverändert, geprüft nach jedem Test). Jeder Test stellt seinen
 * Ausgangszustand wieder her.
 */
class NotificationCenterTest extends IntegrationTestCase
{
    private const CHECKSUM = 'CHECKSUM TABLE tl_nc_notification, tl_nc_message, tl_nc_language, tl_nc_gateway, tl_undo, tl_form, tl_module, tl_calendar_events';

    /** @var array<string, int> form, confirm, cancel, advancement */
    private array $notification;

    private int $form;

    private int $eventB;

    private int $message;

    private int $language;

    private int $mails;

    private int $queue;

    protected function setUp(): void
    {
        parent::setUp();

        $this->eventB = (int) $this->sqlValue("SELECT id FROM tl_calendar_events WHERE alias = 'booking-test-b'");

        if (0 === $this->eventB) {
            $this->markTestSkipped('Booking test data missing (tests/live/booking-testdaten.sh).');
        }

        foreach (['form' => 'Formular', 'confirm' => 'Bestätigung', 'cancel' => 'Storno', 'advancement' => 'Nachrücken'] as $key => $title) {
            $this->notification[$key] = (int) $this->sqlValue("SELECT id FROM tl_nc_notification WHERE title = 'Booking Test $title'");
        }

        $this->form = (int) $this->sqlValue("SELECT id FROM tl_form WHERE alias = 'anmeldung-test'");
        $this->message = (int) $this->sqlValue('SELECT id FROM tl_nc_message WHERE pid = '.$this->notification['form']);
        $this->language = (int) $this->sqlValue("SELECT id FROM tl_nc_language WHERE pid = $this->message AND language = 'de'");
        $this->mails = $this->mailpitCount();
        $this->queue = (int) $this->sqlValue('SELECT COUNT(*) FROM tl_message_queue');
    }

    /**
     * Keine Mail bei allen Pflegeschritten: unabhängig vom Zähler der Bridge.
     */
    protected function assertPostConditions(): void
    {
        $this->assertSame($this->mails, $this->mailpitCount(), 'Mailpit unchanged');
        $this->assertSame($this->queue, (int) $this->sqlValue('SELECT COUNT(*) FROM tl_message_queue'), 'tl_message_queue unchanged');
    }

    public function testShowNamesUsersAndTokens(): void
    {
        $json = $this->ok(['agent:nc:show', (string) $this->notification['form'], '--operator=it-admin']);
        $this->assertSame([['tl_form', $this->form, 'nc_notification', 'Anmeldung Test']], array_map(static fn (array $u): array => [$u['table'], $u['id'], $u['field'], $u['title']], $json['usages']));
        $this->assertContains('form_email', $json['tokens']['email']);
        $this->assertContains('form_email', $json['tokens']['text']);
        $this->assertNotContains('raw_data', $json['tokens']['email'], 'Text tokens are not offered for addresses');
        $this->assertNotContains('form_firstname', $json['tokens']['email'], 'Only e-mail fields of the form are offered for addresses');
        $this->assertContains('form_firstname', $json['tokens']['text']);
        $this->assertSame([], array_values(array_filter($json['tokens']['file'], static fn (string $name): bool => !str_starts_with($name, 'file_'))), 'Attachments: file tokens only');
        $this->assertSame([$this->message], array_column($json['messages'], 'id'));
        // Ohne --with-text keine Adressen, kein Betreff, kein Text.
        $this->assertSame(['id' => $this->language, 'language' => 'de', 'fallback' => true, 'email_mode' => 'textOnly', 'recipients_set' => true], $json['messages'][0]['languages'][0]);
        $this->assertSame(['id', 'title', 'type'], array_keys($json['messages'][0]['gateway']), 'Admin sees gateway details');

        $text = $this->ok(['agent:nc:show', (string) $this->notification['form'], '--with-text', '--operator=it-admin']);
        $this->assertSame($this->sqlValue("SELECT email_text FROM tl_nc_language WHERE id = $this->language"), $text['messages'][0]['languages'][0]['email_text']);

        $json = $this->ok(['agent:nc:show', (string) $this->notification['advancement'], '--operator=it-admin']);
        $this->assertSame([['tl_calendar_events', $this->eventB, 'reg_waitingListAdvancementNotification', 'Booking Test Termin B']], array_map(static fn (array $u): array => [$u['table'], $u['id'], $u['field'], $u['title']], $json['usages']));

        $json = $this->ok(['agent:nc:show', (string) $this->notification['confirm'], '--operator=it-admin']);
        $this->assertSame([['tl_module', 'Booking Test - Bestätigung', 'event_registration_confirm']], array_map(static fn (array $u): array => [$u['table'], $u['title'], $u['expects']], $json['usages']));

        // Unabhängig: alle Verweise der festen Felder und des Booking-Felds per SQL.
        foreach ($this->notification as $id) {
            $expected = $this->sql("SELECT 'tl_form', id, 'nc_notification' FROM tl_form WHERE nc_notification = $id
                UNION ALL SELECT 'tl_module', id, 'nc_notification' FROM tl_module WHERE nc_notification = $id
                UNION ALL SELECT 'tl_module', id, 'nc_activation_notification' FROM tl_module WHERE nc_activation_notification = $id
                UNION ALL SELECT 'tl_calendar_events', id, 'reg_waitingListAdvancementNotification' FROM tl_calendar_events WHERE reg_waitingListAdvancementNotification = $id");
            $json = $this->ok(['agent:nc:show', (string) $id, '--operator=it-admin']);
            $this->assertSame($expected, array_map(static fn (array $u): array => [$u['table'], (string) $u['id'], $u['field']], $json['usages']), "notification $id");
            $this->assertSame([], (array) $json['counts']);
        }
    }

    public function testDeleteIsRefusedWhileInUseAlsoInDryRun(): void
    {
        $before = $this->sql(self::CHECKSUM);
        $users = ['form' => 'tl_form', 'confirm' => 'tl_module', 'cancel' => 'tl_module', 'advancement' => 'tl_calendar_events'];

        foreach ($this->notification as $key => $id) {
            foreach ([[], ['--dry-run']] as $extra) {
                [$exit, $json] = $this->console(['agent:record:delete', 'tl_nc_notification', (string) $id, '--operator=it-admin', ...$extra]);
                $this->assertSame([4, 'conflict'], [$exit, $json['code']], json_encode($json));
                $this->assertSame([$users[$key] => '1'], $json['fields'], $key);
                $this->assertStringContainsString('agent:nc:show '.$id, $json['error']);
            }
        }

        $this->assertSame($before, $this->sql(self::CHECKSUM));

        // --force gilt nur für Tabellen mit Löschschutz.
        [$exit, $json] = $this->console(['agent:record:delete', 'tl_nc_message', (string) $this->message, '--force', '--operator=it-admin', '--dry-run']);
        $this->assertSame([2, 'invalid_input'], [$exit, $json['code']], json_encode($json));
    }

    public function testRightsEditorWithoutModuleIsDeniedAndSeesForeignUsersOnlyAsCounts(): void
    {
        $before = $this->sql(self::CHECKSUM);

        foreach ([['agent:nc:show', (string) $this->notification['form']], ['agent:nc:check']] as $args) {
            [$exit, $json] = $this->console([...$args, '--operator=it-editor']);
            $this->assertSame([3, 'denied'], [$exit, $json['code']], json_encode($json));
            $this->assertStringContainsString('nc_notifications', $json['error']);
        }

        [$exit, $json] = $this->console(['agent:nc:show', (string) $this->notification['form']]);
        $this->assertSame([2, 'invalid_input'], [$exit, $json['code']], 'nc:show requires --operator');

        // Redakteur mit Modul nc_notifications (5.7 zusätzlich Recht tl_nc_notification::delete), ohne Formulare und Themes
        // (tl_module): Formular und Module nur als Anzahl. Rechte nur für diesen Test, danach byteweise zurück.
        $grants = ['modules' => 'nc_notifications'];

        if ('1' === $this->sqlValue("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'tl_user' AND column_name = 'cud'")) {
            $grants['cud'] = 'tl_nc_notification::delete';
        }

        $saved = [];

        foreach ($grants as $column => $value) {
            $saved[$column] = (string) $this->sqlValue("SELECT HEX($column) FROM tl_user WHERE username = 'h.lewis'");
            $granted = serialize([...(array) unserialize((string) hex2bin($saved[$column])), $value]);
            $this->sql("UPDATE tl_user SET $column = UNHEX('".bin2hex($granted)."') WHERE username = 'h.lewis'");
        }

        try {
            $json = $this->ok(['agent:nc:show', (string) $this->notification['form'], '--operator=it-editor']);
            $this->assertSame([], $json['usages']);
            // Ohne Modul nc_gateways: nur die ID des Gateways.
            $this->assertSame(['id' => (int) $this->sqlValue("SELECT gateway FROM tl_nc_message WHERE id = $this->message")], $json['messages'][0]['gateway']);
            $this->assertSame(['tl_form' => 1], $json['counts']);
            $this->assertNotContains('form_email', $json['tokens']['email'], 'No field names of forms the user may not open');

            $json = $this->ok(['agent:nc:show', (string) $this->notification['confirm'], '--operator=it-editor']);
            $this->assertSame(['tl_module' => 1], $json['counts']);

            // Kalender-Modul hat er: Termin B im Detail.
            $json = $this->ok(['agent:nc:show', (string) $this->notification['advancement'], '--operator=it-editor']);
            $this->assertSame([$this->eventB], array_column($json['usages'], 'id'));

            // Der Löschschutz zählt ohne Rechtefilter.
            [$exit, $json] = $this->console(['agent:record:delete', 'tl_nc_notification', (string) $this->notification['form'], '--operator=it-editor']);
            $this->assertSame([4, 'conflict'], [$exit, $json['code']], json_encode($json));
            $this->assertSame(['tl_form' => '1'], $json['fields']);
        } finally {
            foreach ($saved as $column => $hex) {
                $this->sql("UPDATE tl_user SET $column = UNHEX('$hex') WHERE username = 'h.lewis'");
            }
        }

        $this->assertSame($before, $this->sql(self::CHECKSUM));
    }

    public function testForceDeleteLeavesDanglingReferenceUntilUndo(): void
    {
        $id = $this->notification['form'];
        $rows = $this->chain($id);
        $before = $this->sql(self::CHECKSUM);

        $json = $this->ok(['agent:record:delete', 'tl_nc_notification', (string) $id, '--force', '--operator=it-admin']);

        try {
            $this->assertTrue($json['deleted']);
            $this->assertSame(1, $json['usages']);
            $this->assertSame(['tl_nc_message' => 1, 'tl_nc_language' => 1], $json['cascade']);
            $this->assertSame('0', $this->sqlValue("SELECT COUNT(*) FROM tl_nc_notification WHERE id = $id"));
            $this->assertSame((string) $id, $this->sqlValue("SELECT nc_notification FROM tl_form WHERE id = $this->form"));

            foreach ([[], [(string) $id]] as $arg) {
                $check = $this->ok(['agent:nc:check', ...$arg, '--operator=it-admin']);
                $this->assertContains(['dangling_reference', 'tl_form', $this->form, $id], array_map(static fn (array $f): array => [$f['code'], $f['table'] ?? null, $f['id'] ?? null, $f['notification'] ?? null], $check['findings']));
            }
        } finally {
            $undo = $this->ok(['agent:undo', (string) $json['undo_id'], '--operator=it-admin']);
        }

        $this->assertSame([$id], $undo['restored']['tl_nc_notification']);
        $this->assertSame($rows, $this->chain($id), 'Notification, message and language restored with all columns');
        $check = $this->ok(['agent:nc:check', '--operator=it-admin']);
        $this->assertNotContains('dangling_reference', array_column($check['findings'], 'code'));
        $this->assertSame($before, $this->sql(self::CHECKSUM), 'undo removes its entry; everything as before');
    }

    public function testHiddenMessageIsReported(): void
    {
        $id = $this->notification['form'];
        $this->assertSame([], $this->ok(['agent:nc:check', (string) $id, '--operator=it-admin'])['findings']);

        $this->ok(['agent:record:visibility', 'tl_nc_message', (string) $this->message, '--hide', '--operator=it-admin']);

        try {
            $this->assertSame('0', $this->sqlValue("SELECT published FROM tl_nc_message WHERE id = $this->message"));
            $codes = array_column($this->ok(['agent:nc:check', (string) $id, '--operator=it-admin'])['findings'], 'code');
            $this->assertSame(['message_unpublished', 'no_active_message'], $codes);
        } finally {
            $this->ok(['agent:record:visibility', 'tl_nc_message', (string) $this->message, '--show', '--operator=it-admin']);
        }

        $this->assertSame([], $this->ok(['agent:nc:check', (string) $id, '--operator=it-admin'])['findings']);
    }

    public function testFallbackOnSecondLanguageReportsSideEffect(): void
    {
        $created = $this->ok(['agent:record:create', 'tl_nc_language', '--into='.$this->message, '--operator=it-admin'], [
            'language' => 'en', 'fallback' => false, 'recipients' => '##form_email##', 'email_subject' => 'Registration received',
            'email_mode' => 'textOnly', 'email_text' => 'Thank you.',
        ]);
        $second = (int) $created['id'];
        $this->assertSame([], $created['side_effects']);

        try {
            $dry = $this->ok(['agent:record:update', 'tl_nc_language', (string) $second, '--dry-run', '--operator=it-admin'], ['fallback' => true]);
            $expected = [['table' => 'tl_nc_language', 'id' => $this->language, 'language' => 'de', 'field' => 'fallback', 'old' => true, 'new' => false, 'versioned' => false]];
            $this->assertSame($expected, $dry['side_effects'], 'Dry run shows the effect before the rollback');
            $this->assertSame([['1'], ['0']], $this->sql("SELECT fallback FROM tl_nc_language WHERE id IN ($this->language, $second) ORDER BY id"));

            $json = $this->ok(['agent:record:update', 'tl_nc_language', (string) $second, '--operator=it-admin'], ['fallback' => true]);
            $this->assertSame($expected, $json['side_effects']);
            $this->assertSame([['0'], ['1']], $this->sql("SELECT fallback FROM tl_nc_language WHERE id IN ($this->language, $second) ORDER BY id"));
            $this->assertNotContains('message_without_fallback', array_column($this->ok(['agent:nc:check', (string) $this->notification['form'], '--operator=it-admin'])['findings'], 'code'));

            // Zurück: Fallback wieder auf Deutsch; jetzt verliert die zweite Sprache ihn.
            $json = $this->ok(['agent:record:update', 'tl_nc_language', (string) $this->language, '--operator=it-admin'], ['fallback' => true]);
            $this->assertSame([$second], array_column($json['side_effects'], 'id'));
        } finally {
            $this->sql("UPDATE tl_nc_language SET fallback = 1 WHERE id = $this->language");
            $this->ok(['agent:record:delete', 'tl_nc_language', (string) $second, '--operator=it-admin']);
        }

        $this->assertSame([['1']], $this->sql("SELECT fallback FROM tl_nc_language WHERE pid = $this->message"));
    }

    public function testTokenLevels(): void
    {
        $original = (string) $this->sqlValue("SELECT email_text FROM tl_nc_language WHERE id = $this->language");
        $this->ok(['agent:record:update', 'tl_nc_language', (string) $this->language, '--operator=it-admin'], ['email_text' => 'Danke ##form_firstname## ##form_emial## ##foo##.']);

        try {
            // Mit verknüpftem Formular: form_emial gegen dessen Felder → unknown; foo passt auf keine Definition.
            $findings = $this->ok(['agent:nc:check', (string) $this->notification['form'], '--operator=it-admin'])['findings'];
            $this->assertSame([['unknown_token', 'form_emial'], ['unknown_token', 'foo']], array_map(static fn (array $f): array => [$f['code'], $f['token']], $findings));
        } finally {
            $this->ok(['agent:record:update', 'tl_nc_language', (string) $this->language, '--operator=it-admin'], ['email_text' => $original]);
        }

        // core_form ohne verknüpftes Formular: form_emial nur über den Platzhalter gedeckt → unverified; raw_data in Empfängern → falscher Kontext.
        $notification = (int) $this->ok(['agent:record:create', 'tl_nc_notification', '--operator=it-admin'], ['title' => 'N1 Test ohne Formular', 'type' => 'core_form'])['id'];

        try {
            $gateway = (string) $this->sqlValue('SELECT MIN(id) FROM tl_nc_gateway');
            $message = (int) $this->ok(['agent:record:create', 'tl_nc_message', '--into='.$notification, '--operator=it-admin'], ['title' => 'N1 Test', 'gateway' => $gateway, 'published' => true])['id'];
            $this->ok(['agent:record:create', 'tl_nc_language', '--into='.$message, '--operator=it-admin'], [
                'language' => 'de', 'fallback' => true, 'recipients' => '##raw_data##', 'email_subject' => 'Test',
                'email_mode' => 'textOnly', 'email_text' => '##form_emial## ##foo##',
            ]);

            $findings = $this->ok(['agent:nc:check', (string) $notification, '--operator=it-admin'])['findings'];
            $this->assertSame([['unknown_token', 'recipients', 'raw_data'], ['unverified_token', 'email_text', 'form_emial'], ['unknown_token', 'email_text', 'foo']], array_map(static fn (array $f): array => [$f['code'], $f['field'], $f['token']], $findings));
            $this->assertStringContainsString('email context', $findings[0]['detail']);
        } finally {
            // Unbenutzt: ohne --force löschbar.
            $this->ok(['agent:record:delete', 'tl_nc_notification', (string) $notification, '--operator=it-admin']);
        }
    }

    /**
     * Weitere Befunde von nc:check. Zustände, die Contao beim Speichern ablehnt (Altbestand: unbekannter Typ, fehlender
     * Gateway, leere Empfänger, abgelaufene Nachricht), per SQL gesetzt und byteweise zurückgestellt.
     */
    public function testFurtherFindings(): void
    {
        $id = $this->notification['cancel'];
        $message = (int) $this->sqlValue("SELECT id FROM tl_nc_message WHERE pid = $id");
        $language = (int) $this->sqlValue("SELECT id FROM tl_nc_language WHERE pid = $message");
        $chain = $this->chain($id);
        $codes = fn (int $notification): array => array_column($this->ok(['agent:nc:check', (string) $notification, '--operator=it-admin'])['findings'], 'code');
        $this->assertSame(['unverified_token'], $codes($id), 'Baseline: ##reg_email## only via the placeholder reg_*');

        $hex = fn (string $table, string $column, int $row): string => (string) $this->sqlValue("SELECT HEX(CAST(`$column` AS CHAR)) FROM $table WHERE id = $row");
        $cases = [
            'unknown_type' => ['tl_nc_notification', 'type', $id, "'removed_extension_type'", ['unknown_type', 'type_mismatch']],
            'gateway_missing' => ['tl_nc_message', 'gateway', $message, '99999', ['gateway_missing', 'unverified_token']],
            'language_without_recipients' => ['tl_nc_language', 'recipients', $language, "''", ['language_without_recipients']],
            'message_outside_period' => ['tl_nc_message', 'stop', $message, 'CAST(UNIX_TIMESTAMP() - 3600 AS CHAR)', ['message_outside_period', 'unverified_token', 'no_active_message']],
        ];

        foreach ($cases as $case => [$table, $column, $row, $value, $expected]) {
            $original = $hex($table, $column, $row);
            $this->sql("UPDATE $table SET `$column` = $value WHERE id = $row");

            try {
                $this->assertSame($expected, $codes($id), $case);
            } finally {
                $this->sql("UPDATE $table SET `$column` = CONVERT(UNHEX('$original') USING utf8mb4) WHERE id = $row");
            }
        }

        $this->assertSame($chain, $this->chain($id), 'Restored byte by byte');

        // Sprache gelöscht: Nachricht ohne Sprache, agent:undo stellt her.
        $deleted = $this->ok(['agent:record:delete', 'tl_nc_language', (string) $language, '--operator=it-admin']);

        try {
            $this->assertSame(['message_without_language'], $codes($id));
        } finally {
            $this->ok(['agent:undo', (string) $deleted['undo_id'], '--operator=it-admin']);
        }

        $this->assertSame($chain, $this->chain($id));

        // Typ passt nicht zum Verwender: Termin B erwartet event_registration_waiting_list_advancement.
        $advancement = $this->notification['advancement'];
        $this->ok(['agent:record:update', 'tl_nc_notification', (string) $advancement, '--operator=it-admin'], ['type' => 'core_form']);

        try {
            $findings = $this->ok(['agent:nc:check', (string) $advancement, '--operator=it-admin'])['findings'];
            $mismatch = array_values(array_filter($findings, static fn (array $f): bool => 'type_mismatch' === $f['code']));
            $this->assertSame([['tl_calendar_events', $this->eventB, 'event_registration_waiting_list_advancement', 'core_form']], array_map(static fn (array $f): array => [$f['table'], $f['id'], $f['expects'], $f['actual']], $mismatch));
        } finally {
            $this->ok(['agent:record:update', 'tl_nc_notification', (string) $advancement, '--operator=it-admin'], ['type' => 'event_registration_waiting_list_advancement']);
        }

        $this->assertSame(['unverified_token'], $codes($advancement));

        // Text-Token im Adressfeld (Planprüfung): form_firstname ist kein E-Mail-Feld.
        $recipients = (string) $this->sqlValue("SELECT recipients FROM tl_nc_language WHERE id = $this->language");
        $this->ok(['agent:record:update', 'tl_nc_language', (string) $this->language, '--operator=it-admin'], ['recipients' => '##form_firstname##']);

        try {
            $findings = $this->ok(['agent:nc:check', (string) $this->notification['form'], '--operator=it-admin'])['findings'];
            $this->assertSame([['unverified_token', 'recipients', 'form_firstname']], array_map(static fn (array $f): array => [$f['code'], $f['field'], $f['token']], $findings));
            $this->assertStringContainsString('not an e-mail field', $findings[0]['detail']);
        } finally {
            $this->ok(['agent:record:update', 'tl_nc_language', (string) $this->language, '--operator=it-admin'], ['recipients' => $recipients]);
        }
    }

    public function testGatewayIsReadOnly(): void
    {
        $gateway = (string) $this->sqlValue('SELECT MIN(id) FROM tl_nc_gateway');
        $before = $this->sql(self::CHECKSUM);

        foreach ([
            [['agent:record:update', 'tl_nc_gateway', $gateway, '--operator=it-admin'], ['title' => 'x']],
            [['agent:record:update', 'tl_nc_gateway', $gateway, '--operator=it-admin', '--dry-run'], ['title' => 'x']],
            [['agent:record:delete', 'tl_nc_gateway', $gateway, '--operator=it-admin', '--dry-run'], null],
            [['agent:record:create', 'tl_nc_gateway', '--operator=it-admin'], ['title' => 'x', 'type' => 'mailer']],
        ] as [$args, $values]) {
            [$exit, $json] = $this->console($args, $values);
            $this->assertSame([3, 'denied'], [$exit, $json['code']], json_encode($json));
            $this->assertStringContainsString('read-only', $json['error']);
        }

        $this->assertSame($before, $this->sql(self::CHECKSUM));
        $this->assertSame('Mailer Test', $this->ok(['agent:record:get', 'tl_nc_gateway', $gateway])['record']['title']);
    }

    /**
     * @param list<string>                  $args
     * @param array<string, mixed>|null     $stdin
     *
     * @return array<string, mixed>
     */
    private function ok(array $args, array|null $stdin = null): array
    {
        [$exit, $json] = $this->console($args, $stdin);
        $this->assertSame(0, $exit, json_encode($json));

        if (\array_key_exists('mails_triggered', $json)) {
            $this->assertSame(0, $json['mails_triggered'], implode(' ', $args));
        }

        return $json;
    }

    /**
     * Benachrichtigung, Nachrichten und Sprachen mit allen Spalten.
     *
     * @return list<list<list<string>>>
     */
    private function chain(int $id): array
    {
        return [
            $this->sql("SELECT * FROM tl_nc_notification WHERE id = $id"),
            $this->sql("SELECT * FROM tl_nc_message WHERE pid = $id ORDER BY id"),
            $this->sql("SELECT l.* FROM tl_nc_language l JOIN tl_nc_message m ON l.pid = m.id WHERE m.pid = $id ORDER BY l.id"),
        ];
    }

    private function mailpitCount(): int
    {
        $output = $this->exec(['ddev', 'exec', 'curl', '-s', 'http://localhost:8025/api/v1/messages?limit=1'], null, $exit);
        $this->assertSame(0, $exit, $output);

        return (int) json_decode($output, true, 512, JSON_THROW_ON_ERROR)['messages_count'];
    }
}
