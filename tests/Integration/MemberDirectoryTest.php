<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Tests\Integration;

/**
 * Schutz für mandrael/contao-member-directory und Mitglieder:
 * tl_member über do=member mit Modulprüfung, Veröffentlichung nur mit --publish, Anträge und ihre Standorte gesperrt,
 * Newsletter-Nebenwirkungen nur mit --force, Löschschutz für den Mitgliedsordner, inconsistent nach Fehler, Netzwerk-Zähler.
 * Braucht die MD-Testdaten (tests/live/md-testdaten.sh) und die Nominatim-Attrappe (public/acli-nominatim.php, Protokoll
 * var/acli-nominatim.log). Nachweise per SQL, Dateisystem, HTTP und Protokoll der Attrappe. Tests, die schreiben, setzen
 * die Instanz mit tests/live/md-reset.sh zurück (DB-Snapshot und Dateiarchiv).
 */
class MemberDirectoryTest extends IntegrationTestCase
{
    private const CHECKSUM = 'CHECKSUM TABLE tl_member, tl_member_location, tl_newsletter_recipients, tl_files, tl_undo, tl_version';

    /** @var array<string, mixed> */
    private array $fx;

    private int $mails;

    private string $checksum;

    private bool $reset = false;

    protected function setUp(): void
    {
        parent::setUp();

        if (null === $this->sqlValue("SHOW TABLES LIKE 'tl_member_location'")) {
            $this->markTestSkipped('mandrael/contao-member-directory is not installed.');
        }

        $file = \dirname(__DIR__).'/live/md-fixture-'.$this->contaoVersion().'.json';

        if (!is_file($file)) {
            $this->markTestSkipped('MD test data missing (tests/live/md-testdaten.sh).');
        }

        $this->fx = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('Beispiel', $this->sqlValue('SELECT lastname FROM tl_member WHERE id = '.$this->fx['erika']), 'MD test data must be in place (tests/live/md-reset.sh)');
        $this->assertSame('pending', $this->sqlValue('SELECT dirApplication FROM tl_member WHERE id = '.$this->fx['lena']));
        $this->mails = $this->mailpitCount();
        $this->checksum = $this->checksum();
    }

    protected function tearDown(): void
    {
        if ($this->reset) {
            $this->exec([\dirname(__DIR__).'/live/md-reset.sh', $this->dir()], null, $exit);
            $this->assertSame(0, $exit, 'md-reset.sh');
        }

        parent::tearDown();
    }

    protected function assertPostConditions(): void
    {
        $this->assertSame($this->mails, $this->mailpitCount(), 'No mail from any member directory write');
    }

    public function testMembersAreWrittenThroughTheCoreModuleWithItsPalette(): void
    {
        // Ohne Vorgabe wählte die Bridge member_directory (BE_MOD content vor accounts), dessen Palette language nicht hat.
        $json = $this->ok(['agent:record:create', 'tl_member', '--dry-run', '--operator=it-admin'], ['firstname' => 'Paul', 'lastname' => 'Probe', 'email' => 'paul.probe@example.test', 'language' => 'de']);
        $this->assertContains('language', $json['changed']);
        // Wie das Backend-Formular: dirAlias leer gepostet, der save_callback des Bundles erzeugt ihn.
        $this->assertSame('paul-probe', $json['values']['dirAlias']);
        $this->assertSame($this->checksum, $this->checksum());
    }

    public function testTheChosenModuleMustBeAllowed(): void
    {
        $original = $this->sql("SELECT inherit, modules, `groups` FROM tl_user WHERE username = 'h.lewis'")[0];
        $group = $this->sqlValue("SELECT id FROM tl_user_group WHERE name = 'ACLI Verzeichnis'");
        $location = (string) $this->fx['location'];

        try {
            $this->sql("UPDATE tl_user SET `groups` = 'a:2:{i:0;s:1:\"1\";i:1;s:1:\"$group\";}', modules = 'a:1:{i:0;s:16:\"member_directory\";}' WHERE username = 'h.lewis'");
            // Contaos Voter ließe tl_member über member_directory zu; geschrieben würde aber mit der Kernpalette (do=member).
            $this->refused(['agent:record:update', 'tl_member', (string) $this->fx['max'], '--dry-run', '--operator=it-editor'], ['dirJobTitle' => 'X'], 3, 'denied');
            $this->ok(['agent:record:update', 'tl_member_location', $location, '--dry-run', '--operator=it-editor'], ['label' => 'X']);

            // Undo eines Mitglieds (Eintrag des Redakteurs) braucht ebenfalls das Modul member.
            $this->reset = true;
            $undo = (string) $this->ok(['agent:record:delete', 'tl_member', (string) $this->fx['max'], '--operator=it-admin'])['undo_id'];
            $this->sql("UPDATE tl_undo SET pid = (SELECT id FROM tl_user WHERE username = 'h.lewis') WHERE id = $undo");
            $this->refused(['agent:undo', $undo, '--operator=it-editor'], null, 3, 'denied');
            $this->assertNull($this->sqlValue('SELECT id FROM tl_member WHERE id = '.$this->fx['max']));

            $this->sql("UPDATE tl_user SET modules = 'a:1:{i:0;s:6:\"member\";}' WHERE username = 'h.lewis'");
            $this->ok(['agent:undo', $undo, '--publish', '--operator=it-editor']);
            $this->assertSame((string) $this->fx['max'], $this->sqlValue('SELECT id FROM tl_member WHERE id = '.$this->fx['max']));
            $this->ok(['agent:record:update', 'tl_member', (string) $this->fx['max'], '--dry-run', '--operator=it-editor'], ['dirJobTitle' => 'X']);
            $this->refused(['agent:record:update', 'tl_member_location', $location, '--dry-run', '--operator=it-editor'], ['label' => 'X'], 3, 'denied');
        } finally {
            [$inherit, $modules, $groups] = $original;
            $this->sql(\sprintf("UPDATE tl_user SET inherit = '%s', modules = %s, `groups` = %s WHERE username = 'h.lewis'", $inherit, 'NULL' === $modules ? 'NULL' : "'".addslashes($modules)."'", 'NULL' === $groups ? 'NULL' : "'".addslashes($groups)."'"));
        }
    }

    public function testPublishingNeedsTheExplicitOption(): void
    {
        $max = (string) $this->fx['max'];
        $erika = (string) $this->fx['erika'];
        $location = (string) $this->fx['location'];

        foreach ([['dirPublish' => true], ['start' => '1893456000'], ['groups' => ['1']], ['dirAccessSetup' => true], ['login' => true]] as $values) {
            $json = $this->refused(['agent:record:update', 'tl_member', $max, '--operator=it-admin'], $values, 2, 'invalid_input');
            $this->assertSame([key($values) => 'needs --publish'], $json['fields']);
        }

        // Schreibweisen, die Contao als '1' speichern würde (Zahl als Text, Trimmen, Entitäten): mehrdeutig, Exit 2.
        // Als rohes JSON, damit 1.0 eine Gleitkommazahl bleibt.
        foreach (['1.0', '" 1"', '"&#49;"', '"1\\n"'] as $value) {
            foreach (['dirPublish', 'dirAccessSetup', 'login'] as $field) {
                $this->assertSame([$field => 'true or false'], $this->refused(['agent:record:update', 'tl_member', $max, '--operator=it-admin'], '{"'.$field.'":'.$value.'}', 2, 'invalid_input')['fields'], $value);
            }

            $this->assertSame(['published' => 'true or false'], $this->refused(['agent:record:create', 'tl_member_location', '--into='.$erika, '--operator=it-admin'], '{"label":"Neu","city":"Wels","country":"AT","published":'.$value.'}', 2, 'invalid_input')['fields']);
        }

        $this->refused(['agent:record:update', 'tl_member', $max, '--operator=it-admin'], ['groups' => ['3 ']], 2, 'invalid_input');

        $this->refused(['agent:record:create', 'tl_member_location', '--into='.$erika, '--dry-run', '--operator=it-admin'], ['label' => 'Neu', 'city' => 'Wels', 'country' => 'AT'], 2, 'invalid_input');
        $this->refused(['agent:record:move', 'tl_member_location', $location, '--into='.$max, '--operator=it-admin'], null, 2, 'invalid_input');

        // Zurücknehmen geht ohne Option; ein neuer Standort ausdrücklich unveröffentlicht ebenso.
        $this->ok(['agent:record:update', 'tl_member', $erika, '--dry-run', '--operator=it-admin'], ['dirPublish' => false]);
        $this->ok(['agent:record:create', 'tl_member_location', '--into='.$erika, '--dry-run', '--operator=it-admin'], ['label' => 'Neu', 'city' => 'Wels', 'country' => 'AT', 'published' => false]);
        $this->assertSame($this->checksum, $this->checksum());

        // visibility --show eines gesperrten Kontos veröffentlicht; --hide nicht.
        $this->sql("UPDATE tl_member SET disable = 1 WHERE id = $max");

        try {
            $this->refused(['agent:record:visibility', 'tl_member', $max, '--show', '--dry-run', '--operator=it-admin'], null, 2, 'invalid_input');
        } finally {
            $this->sql("UPDATE tl_member SET disable = 0 WHERE id = $max");
        }

        // Mit --publish wirksam: Profil, Sitemap, Seitencache; Max hat keine Koordinaten → Geocoding über die Attrappe.
        $this->reset = true;
        $this->warmCache('verzeichnis-test.html');
        $this->assertStringStartsWith('HTTP/2 404', $this->http('verzeichnis-test/max-muster.html')[0]);
        $log = $this->nominatimCalls();
        $json = $this->ok(['agent:record:update', 'tl_member', $max, '--publish', '--operator=it-admin'], ['dirPublish' => true]);
        $this->assertEquals((object) ['127.0.0.1' => 1], (object) $json['http_requests']);
        $this->assertSame($log + 1, $this->nominatimCalls());
        $this->assertStringStartsWith('HTTP/2 200', $this->http('verzeichnis-test/max-muster.html')[0]);
        $this->assertDoesNotMatchRegularExpression('/contao-cache: fresh/i', $this->http('verzeichnis-test.html')[0]);
        $this->assertStringContainsString('verzeichnis-test/max-muster.html', $this->http('sitemap.xml')[1]);
        $this->assertNotSame('', $this->sqlValue("SELECT dirLatitude FROM tl_member WHERE id = $max"));
    }

    public function testUndoAndVersionRestoreOfPublishedStatesNeedTheOption(): void
    {
        $erika = (string) $this->fx['erika'];
        $this->reset = true;

        $this->ok(['agent:record:update', 'tl_member', $erika, '--operator=it-admin'], ['dirPublish' => false]);
        $previous = (int) $this->sqlValue("SELECT MAX(version) - 1 FROM tl_version WHERE fromTable = 'tl_member' AND pid = $erika");
        $this->refused(['agent:version:restore', 'tl_member', $erika, (string) $previous, '--operator=it-admin'], null, 2, 'invalid_input');
        $this->assertSame('', $this->sqlValue("SELECT dirPublish FROM tl_member WHERE id = $erika"));
        $this->ok(['agent:version:restore', 'tl_member', $erika, (string) $previous, '--publish', '--operator=it-admin']);
        $this->assertSame('1', $this->sqlValue("SELECT dirPublish FROM tl_member WHERE id = $erika"));

        $undo = $this->ok(['agent:record:delete', 'tl_member', $erika, '--force', '--operator=it-admin'])['undo_id'];
        $json = $this->refused(['agent:undo', (string) $undo, '--operator=it-admin'], null, 2, 'invalid_input');
        $this->assertArrayHasKey('tl_member.'.$erika, $json['fields']);
        $this->assertNull($this->sqlValue("SELECT id FROM tl_member WHERE id = $erika"));
        $this->ok(['agent:undo', (string) $undo, '--publish', '--operator=it-admin']);
        $this->assertSame($erika, $this->sqlValue("SELECT id FROM tl_member WHERE id = $erika"));
    }

    public function testUndoOfAMemberNeedsTheOptionUnlessFullyRetracted(): void
    {
        $max = (string) $this->fx['max'];
        $this->reset = true;
        $restore = function (array $set, bool $refused) use ($max): void {
            $this->sql(\sprintf('UPDATE tl_member SET %s WHERE id = %s', implode(', ', array_map(static fn ($f, $v) => "`$f` = '$v'", array_keys($set), $set)), $max));
            $undo = (string) $this->ok(['agent:record:delete', 'tl_member', $max, '--force', '--operator=it-admin'])['undo_id'];

            if ($refused) {
                $this->assertSame(['tl_member.'.$max => 'needs --publish'], $this->refused(['agent:undo', $undo, '--operator=it-admin'], null, 2, 'invalid_input')['fields'], json_encode($set));
                $this->assertNull($this->sqlValue("SELECT id FROM tl_member WHERE id = $max"));
                $this->ok(['agent:undo', $undo, '--publish', '--operator=it-admin']);
            } else {
                $this->ok(['agent:undo', $undo, '--operator=it-admin']);
            }

            $this->assertSame($max, $this->sqlValue("SELECT id FROM tl_member WHERE id = $max"));
        };

        // Nicht veröffentlicht, aber Konto aktiv, Login oder Zugang: Wiederherstellen gibt Zugang zurück.
        $restore(['dirPublish' => '', 'disable' => '0', 'login' => '0', 'dirAccessSetup' => ''], true);
        $restore(['disable' => '1', 'login' => '1'], true);
        $restore(['login' => '0', 'dirAccessSetup' => '1'], true);
        // Ganz zurückgenommen: ohne Option.
        $restore(['dirAccessSetup' => ''], false);
    }

    public function testDatesEqualInTheFormatPrecisionAreNotShortened(): void
    {
        $max = (string) $this->fx['max'];
        $this->reset = true;
        // Gespeichert mit Sekunden; das Eingabeformat kennt nur Minuten. Unverändert zurückgesendet (wie aus record:get)
        // oder innerhalb derselben Minute: nichts posten, sonst würde 00:00:50 zu 00:00:00 (früher veröffentlicht).
        $this->sql("UPDATE tl_member SET start = '1893456050' WHERE id = $max");

        foreach ([1893456050, 1893456020] as $start) {
            $this->ok(['agent:record:update', 'tl_member', $max, '--operator=it-admin'], ['start' => $start, 'city' => 'Linz']);
            $this->assertSame('1893456050', $this->sqlValue("SELECT start FROM tl_member WHERE id = $max"), (string) $start);
        }

        $this->assertSame(['start' => 'needs --publish'], $this->refused(['agent:record:update', 'tl_member', $max, '--operator=it-admin'], ['start' => 1893455990], 2, 'invalid_input')['fields']);
    }

    public function testVersionRestoreCannotChangeTheApplicationStatus(): void
    {
        $erika = (string) $this->fx['erika'];
        $version = (int) $this->sqlValue("SELECT MAX(version) FROM tl_version WHERE fromTable = 'tl_member' AND pid = $erika");
        // Eine Version aus der Antragszeit (per SQL nachgestellt): dirApplication = pending.
        $data = unserialize((string) hex2bin((string) $this->sqlValue("SELECT HEX(data) FROM tl_version WHERE fromTable = 'tl_member' AND pid = $erika AND version = $version")), ['allowed_classes' => false]);
        $data['dirApplication'] = 'pending';
        $this->reset = true;
        $this->sql("UPDATE tl_version SET data = UNHEX('".bin2hex(serialize($data))."') WHERE fromTable = 'tl_member' AND pid = $erika AND version = $version");

        $this->refused(['agent:version:restore', 'tl_member', $erika, (string) $version, '--publish', '--operator=it-admin'], null, 3, 'denied');
        $this->assertSame('', $this->sqlValue("SELECT dirApplication FROM tl_member WHERE id = $erika"));
    }

    public function testApplicationsAndTheirLocationsAreReadOnly(): void
    {
        $lena = (string) $this->fx['lena'];

        $this->refused(['agent:record:update', 'tl_member', $lena, '--dry-run', '--operator=it-admin'], ['city' => 'Graz'], 3, 'denied');
        $this->refused(['agent:record:visibility', 'tl_member', $lena, '--hide', '--dry-run', '--operator=it-admin'], null, 3, 'denied');
        $this->refused(['agent:record:delete', 'tl_member', $lena, '--dry-run', '--operator=it-admin'], null, 3, 'denied');
        $this->refused(['agent:record:create', 'tl_member_location', '--into='.$lena, '--dry-run', '--operator=it-admin'], ['label' => 'X', 'city' => 'Graz', 'country' => 'AT', 'published' => false], 3, 'denied');
        // Lesbar und filterbar, nie schreibbar.
        $this->assertSame([['id' => (int) $lena]], array_map(static fn (array $row): array => ['id' => $row['id']], $this->okRead(['agent:record:list', 'tl_member', '--where=dirApplication=pending', '--fields=id'])['rows']));
        $this->assertSame('pending', $this->okRead(['agent:record:get', 'tl_member', $lena])['record']['dirApplication']);
        $this->refused(['agent:record:update', 'tl_member', (string) $this->fx['erika'], '--dry-run', '--operator=it-admin'], ['dirApplication' => ''], 2, 'not_in_palette');

        // Ein Standort unter einem Antrag (per SQL, kein Bridge-Weg legt ihn an): ändern, verschieben, löschen gesperrt.
        $this->sql("INSERT INTO tl_member_location (pid, tstamp, sorting, label, city, country, published) VALUES ($lena, UNIX_TIMESTAMP(), 128, 'Antrag Test', 'Graz', 'AT', '')");
        $id = (string) $this->sqlValue("SELECT id FROM tl_member_location WHERE label = 'Antrag Test'");

        try {
            $this->refused(['agent:record:update', 'tl_member_location', $id, '--dry-run', '--operator=it-admin'], ['label' => 'Y'], 3, 'denied');
            $this->refused(['agent:record:move', 'tl_member_location', $id, '--into='.$this->fx['erika'], '--publish', '--operator=it-admin'], null, 3, 'denied');
            $this->refused(['agent:record:move', 'tl_member_location', (string) $this->fx['location'], '--into='.$lena, '--publish', '--operator=it-admin'], null, 3, 'denied');
            $this->refused(['agent:record:delete', 'tl_member_location', $id, '--dry-run', '--operator=it-admin'], null, 3, 'denied');
        } finally {
            $this->sql("DELETE FROM tl_member_location WHERE id = $id");
        }

        $this->assertSame($this->checksum, $this->checksum());
    }

    public function testNewsletterSideEffectsNeedForce(): void
    {
        $erika = (string) $this->fx['erika'];
        $recipient = $this->fx['recipient'];

        // Teiländerung an einem gesperrten Konto: disable geht unverändert mit, das inaktive Abo bleibt inaktiv.
        $this->sql("UPDATE tl_member SET disable = 1 WHERE id = $erika");
        $this->sql("UPDATE tl_newsletter_recipients SET active = 0 WHERE id = $recipient");
        $this->reset = true;
        $json = $this->ok(['agent:record:update', 'tl_member', $erika, '--operator=it-admin'], ['dirJobTitle' => 'Teiländerung']);
        // tl_member.newsletter schreibt Newsletter::updateAccount() aus den Abos neu (docs/grenzen.md); disable bleibt.
        $this->assertSame(['dirJobTitle'], array_values(array_diff($json['changed'], ['newsletter'])));
        $this->assertSame('1', $this->sqlValue("SELECT disable FROM tl_member WHERE id = $erika"));
        $this->assertSame('0', $this->sqlValue("SELECT active FROM tl_newsletter_recipients WHERE id = $recipient"));
        $this->sql("UPDATE tl_member SET disable = 0 WHERE id = $erika");
        $this->sql("UPDATE tl_newsletter_recipients SET active = 1 WHERE id = $recipient");

        // Nicht gesperrtes Konto, inaktives Abo, nur city: Newsletter::updateAccount() und der save_callback an disable
        // schalteten es sonst aktiv.
        $this->sql("UPDATE tl_newsletter_recipients SET active = 0 WHERE id = $recipient");
        $this->ok(['agent:record:update', 'tl_member', $erika, '--operator=it-admin'], ['city' => 'Salzburg-Stadt']);
        $this->assertSame('0', $this->sqlValue("SELECT active FROM tl_newsletter_recipients WHERE id = $recipient"));
        $this->sql("UPDATE tl_newsletter_recipients SET active = 1 WHERE id = $recipient");

        // Abo über das Feld newsletter anlegen (Newsletter::synchronize()): neu angelegte Abos zählen auch.
        $max = (string) $this->fx['max'];
        $this->assertSame(['created' => '1'], $this->refused(['agent:record:update', 'tl_member', $max, '--operator=it-admin'], ['newsletter' => [(string) $this->fx['channel']]], 4, 'conflict')['fields']);
        $this->assertSame('0', $this->sqlValue("SELECT COUNT(*) FROM tl_newsletter_recipients WHERE email = 'max.muster@example.test'"));

        // Beim Anlegen legt Contao kein Abo an (Newsletter::synchronize() sieht noch keine E-Mail in der Zeile), wie im
        // Backend; das Feld newsletter steht trotzdem. --force ist an create für tl_member zulässig wie an update.
        $new = ['firstname' => 'Nora', 'lastname' => 'Neu', 'email' => 'nora.neu@example.test', 'newsletter' => [(string) $this->fx['channel']]];
        $this->ok(['agent:record:create', 'tl_member', '--force', '--dry-run', '--operator=it-admin'], $new);
        $json = $this->ok(['agent:record:create', 'tl_member', '--operator=it-admin'], $new);
        $this->assertArrayNotHasKey('newsletter_changes', $json);
        $this->assertSame('0', $this->sqlValue("SELECT COUNT(*) FROM tl_newsletter_recipients WHERE email = 'nora.neu@example.test'"));
        $this->refused(['agent:record:create', 'tl_member_location', '--into='.$max, '--force', '--dry-run', '--operator=it-admin'], ['label' => 'X', 'published' => false], 2, 'invalid_input');

        // E-Mail auf eine schon abonnierte Adresse: Newsletter::updateAccount() löschte das alte Abo.
        $this->sql("INSERT INTO tl_newsletter_recipients (pid, tstamp, email, active) VALUES ({$this->fx['channel']}, UNIX_TIMESTAMP(), 'andere.adresse@example.test', 1)");
        $before = $this->sql('SELECT id, email, active FROM tl_newsletter_recipients ORDER BY id');

        $log = $this->nominatimCalls();

        foreach (['--dry-run', '--if-match='.$this->fingerprint('tl_member', $erika)] as $option) {
            // Zugleich eine neue Straße: der Konflikt fällt vor den onsubmit_callbacks, Nominatim bleibt unberührt.
            $json = $this->refused(['agent:record:update', 'tl_member', $erika, $option, '--operator=it-admin'], ['email' => 'andere.adresse@example.test', 'street' => 'Neue Straße 1'], 4, 'conflict');
            $this->assertSame($log, $this->nominatimCalls());
            $this->assertSame(['deleted' => '1'], $json['fields']);
            $this->assertSame($before, $this->sql('SELECT id, email, active FROM tl_newsletter_recipients ORDER BY id'));
            $this->assertSame('erika.beispiel@example.test', $this->sqlValue("SELECT email FROM tl_member WHERE id = $erika"));
        }

        $this->refused(['agent:record:update', 'tl_member_location', (string) $this->fx['location'], '--force', '--dry-run', '--operator=it-admin'], ['label' => 'X'], 2, 'invalid_input');
        $json = $this->ok(['agent:record:update', 'tl_member', $erika, '--force', '--operator=it-admin'], ['email' => 'andere.adresse@example.test']);
        $this->assertEquals((object) ['deleted' => 1], (object) $json['newsletter_changes']);
        $this->assertNull($this->sqlValue("SELECT id FROM tl_newsletter_recipients WHERE id = $recipient"));
    }

    public function testDeletingAMemberWithFilesOrSubscriptionsNeedsForce(): void
    {
        $erika = (string) $this->fx['erika'];
        $folder = 'files/member-directory/'.$erika;

        foreach ([['--dry-run'], []] as $options) {
            $json = $this->refused(['agent:record:delete', 'tl_member', $erika, ...$options, '--operator=it-admin'], null, 4, 'conflict');
            $this->assertSame(['files' => '2', 'bytes' => (string) $this->bytes($folder), 'folder' => $folder, 'newsletter_recipients' => '1'], $json['fields']);
            $this->assertFilesIntact();
            $this->assertSame($this->checksum, $this->checksum());
        }

        $json = $this->ok(['agent:record:delete', 'tl_member', $erika, '--dry-run', '--force', '--operator=it-admin']);
        $this->assertEquals((object) ['folder' => $folder, 'files' => 2, 'bytes' => $this->bytes($folder)], (object) $json['files_lost']);
        $this->assertSame(1, $json['newsletter_lost']);
        $this->assertEquals((object) ['tl_member_location' => 1], (object) $json['cascade']);
        $this->assertFilesIntact();
        $this->assertSame($this->checksum, $this->checksum());

        // Ohne Ordner und Abo: kein Schutz. Ein leerer Ordner schützt (Bedingung des Bundles: is_dir).
        $max = (string) $this->fx['max'];
        $this->assertNull($this->ok(['agent:record:delete', 'tl_member', $max, '--dry-run', '--operator=it-admin'])['files_lost']);
        $this->reset = true;
        $this->ok(['agent:file:mkdir', 'files/member-directory/'.$max, '--operator=it-admin']);
        $this->assertSame('0', $this->refused(['agent:record:delete', 'tl_member', $max, '--dry-run', '--operator=it-admin'], null, 4, 'conflict')['fields']['files']);

        // Nicht vollständig ermittelbar → Exit 2, auch mit --force.
        $locked = $this->dir().'/'.$folder.'/gesperrt';
        mkdir($locked);
        chmod($locked, 0);

        try {
            $this->refused(['agent:record:delete', 'tl_member', $erika, '--force', '--operator=it-admin'], null, 2, 'invalid_input');
        } finally {
            chmod($locked, 0755);
            rmdir($locked);
        }

        $this->assertFilesIntact();

        $json = $this->ok(['agent:record:delete', 'tl_member', $erika, '--force', '--operator=it-admin']);
        $this->assertSame(1, $json['newsletter_lost']);
        $this->assertDirectoryDoesNotExist($this->dir().'/'.$folder);
        $this->assertSame('0', $this->sqlValue("SELECT COUNT(*) FROM tl_files WHERE path LIKE '$folder%'"));
        $this->assertSame('0', $this->sqlValue("SELECT COUNT(*) FROM tl_newsletter_recipients WHERE email = 'erika.beispiel@example.test'"));

        // Undo bringt Mitglied und Standort, nicht die Dateien und nicht das Abo.
        $this->ok(['agent:undo', (string) $json['undo_id'], '--publish', '--operator=it-admin']);
        $this->assertSame('1', $this->sqlValue("SELECT COUNT(*) FROM tl_member_location WHERE pid = $erika"));
        $this->assertDirectoryDoesNotExist($this->dir().'/'.$folder);
        $this->assertSame('0', $this->sqlValue("SELECT COUNT(*) FROM tl_newsletter_recipients WHERE email = 'erika.beispiel@example.test'"));
    }

    /**
     * Fälle mit einem DCA-Haken in der Instanz (tests/live/md-dca-hooks.php, nur während dieses Tests): gleichzeitige
     * Änderung zwischen Lesen und Transaktion, Fehler nach dem Ordner-Callback (ganz und teilweise gelöscht).
     */
    public function testConcurrentChangesAndFailuresAfterTheFolderCallback(): void
    {
        $erika = (string) $this->fx['erika'];
        $hook = $this->dir().'/contao/dca/tl_member.php';
        $this->assertFileDoesNotExist($hook);
        $this->reset = true;
        mkdir(\dirname($hook), 0755, true);
        copy(\dirname(__DIR__).'/live/md-dca-hooks.php', $hook);
        $folder = $this->dir().'/files/member-directory/'.$erika;

        try {
            $this->exec(['ddev', 'exec', 'contao-console', 'cache:clear'], null, $exit);

            // Zurückgenommen, während der Agent noch den alten Stand kennt: erneutes Setzen veröffentlicht, braucht --publish.
            file_put_contents($this->dir().'/var/acli-md-sql-on-load', "UPDATE tl_member SET dirPublish = '' WHERE id = $erika");
            $this->assertSame(['dirPublish' => 'needs --publish'], $this->refused(['agent:record:update', 'tl_member', $erika, '--operator=it-admin'], ['dirPublish' => true], 2, 'invalid_input')['fields']);
            $this->assertSame('', $this->sqlValue("SELECT dirPublish FROM tl_member WHERE id = $erika"));
            $this->sql("UPDATE tl_member SET dirPublish = '1' WHERE id = $erika");

            // Teilweise gelöscht: ein schreibgeschützter Unterordner bleibt stehen, die übrigen Dateien sind weg.
            mkdir($folder.'/fest');
            file_put_contents($folder.'/fest/bleibt.txt', 'acli');
            chmod($folder.'/fest', 0555);
            touch($this->dir().'/var/acli-md-fail-after-delete');
            $json = $this->refused(['agent:record:delete', 'tl_member', $erika, '--force', '--operator=it-admin'], null, 1, 'inconsistent');
            $this->assertSame(['folder' => 'files/member-directory/'.$erika, 'files_before' => '3', 'files_after' => '1'], array_intersect_key($json['fields'], ['folder' => 1, 'files_before' => 1, 'files_after' => 1]));
            $this->assertFileDoesNotExist($folder.'/document-2.pdf');
            $this->assertSame($erika, $this->sqlValue("SELECT id FROM tl_member WHERE id = $erika"));
            chmod($folder.'/fest', 0755);
            unlink($folder.'/fest/bleibt.txt');
            rmdir($folder.'/fest');

            // Ganz gelöscht.
            $this->exec([\dirname(__DIR__).'/live/md-reset.sh', $this->dir()], null, $exit);
            $this->assertSame(0, $exit);
            $json = $this->refused(['agent:record:delete', 'tl_member', $erika, '--force', '--operator=it-admin'], null, 1, 'inconsistent');
            $this->assertStringContainsString('Do not retry', $json['error']);
            $this->assertSame(['2', '0'], [$json['fields']['files_before'], $json['fields']['files_after']]);
            $this->assertDirectoryDoesNotExist($folder);
            $this->assertSame($erika, $this->sqlValue("SELECT id FROM tl_member WHERE id = $erika"));
            $this->assertSame('3', $this->sqlValue("SELECT COUNT(*) FROM tl_files WHERE path LIKE 'files/member-directory/$erika%'"));
        } finally {
            if (is_dir($folder.'/fest')) {
                chmod($folder.'/fest', 0755);
            }

            foreach (['acli-md-fail-after-delete', 'acli-md-sql-on-load'] as $marker) {
                if (is_file($this->dir().'/var/'.$marker)) {
                    unlink($this->dir().'/var/'.$marker);
                }
            }

            unlink($hook);
            rmdir(\dirname($hook));
            rmdir(\dirname($hook, 2));
        }
    }

    public function testGeocodingIsPreviewedAndCountedOnlyForRealWrites(): void
    {
        $erika = (string) $this->fx['erika'];
        $log = $this->nominatimCalls();

        $json = $this->ok(['agent:record:update', 'tl_member', $erika, '--dry-run', '--operator=it-admin'], ['street' => 'Musterweg 9']);
        $this->assertSame(['likely', false], [$json['geocoding'], $json['onsubmit_run']]);
        $this->assertEquals((object) [], (object) $json['http_requests']);
        $this->assertSame($log, $this->nominatimCalls());
        $this->assertSame('unlikely', $this->ok(['agent:record:update', 'tl_member', $erika, '--dry-run', '--operator=it-admin'], ['street' => 'Musterweg 9', 'dirLatitude' => '47.7', 'dirLongitude' => '13.1'])['geocoding']);

        $this->reset = true;
        $json = $this->ok(['agent:record:update', 'tl_member', $erika, '--operator=it-admin'], ['street' => 'Musterweg 9']);
        $this->assertEquals((object) ['127.0.0.1' => 1], (object) $json['http_requests']);
        $this->assertSame($log + 1, $this->nominatimCalls());
        $this->assertEquals((object) [], (object) $this->ok(['agent:record:update', 'tl_member', $erika, '--operator=it-admin'], ['street' => 'Musterweg 10', 'dirLatitude' => '47.7', 'dirLongitude' => '13.1'])['http_requests']);
        $this->assertSame($log + 1, $this->nominatimCalls());
        // Die echte Adresse ist in der Instanz auf die Attrappe umgebogen (fail-closed).
        // ahosts wie PHP (getaddrinfo); getent hosts fragt zuerst IPv6 und fände dann die echte Adresse per DNS.
        $this->assertStringStartsWith('127.0.0.1', trim($this->exec(['ddev', 'exec', 'getent', 'ahosts', 'nominatim.openstreetmap.org'], null, $exit)));
    }

    public function testSecretColumnsStayHidden(): void
    {
        $record = $this->okRead(['agent:record:get', 'tl_member', (string) $this->fx['erika']])['record'];

        foreach (['password', 'dirSelfDocument', 'dirAddressHash', 'dirGeocodeDirty', 'emailChangeAnchorHash', 'emailChangeAnchorEmail', 'emailChangeAnchorPending'] as $column) {
            $this->assertArrayNotHasKey($column, $record);
        }

        $this->refused(['agent:record:list', 'tl_member', '--where=emailChangeAnchorHash=x'], null, 3, 'denied');
    }

    /**
     * @param list<string>                $args
     * @param array<string, mixed>|null   $stdin
     *
     * @return array<string, mixed>
     */
    private function ok(array $args, array|null $stdin = null): array
    {
        [$exit, $json] = $this->console($args, $stdin);
        $this->assertSame(0, $exit, json_encode($json, JSON_UNESCAPED_UNICODE));

        return $json;
    }

    /**
     * @param list<string> $args
     *
     * @return array<string, mixed>
     */
    private function okRead(array $args): array
    {
        return $this->ok($args);
    }

    /**
     * @param list<string>                     $args
     * @param array<string, mixed>|string|null $stdin JSON-Werte oder rohes JSON
     *
     * @return array<string, mixed>
     */
    private function refused(array $args, array|string|null $stdin, int $exitCode, string $code): array
    {
        [$exit, $json] = $this->console($args, $stdin);
        $this->assertSame([$exitCode, $code], [$exit, $json['code'] ?? null], json_encode($json, JSON_UNESCAPED_UNICODE));

        return $json;
    }

    private function assertFilesIntact(): void
    {
        foreach ($this->fx['sha256'] as $name => $sha) {
            $this->assertSame($sha, hash_file('sha256', $this->dir().'/files/member-directory/'.$this->fx['erika'].'/'.$name), $name);
        }
    }

    private function bytes(string $folder): int
    {
        return array_sum(array_map('filesize', glob($this->dir().'/'.$folder.'/*') ?: []));
    }

    private function fingerprint(string $table, string $id): string
    {
        return $this->okRead(['agent:record:get', $table, $id])['fingerprint'];
    }

    private function checksum(): string
    {
        return json_encode($this->sql(self::CHECKSUM), JSON_THROW_ON_ERROR);
    }

    private function nominatimCalls(): int
    {
        $file = $this->dir().'/var/acli-nominatim.log';

        return is_file($file) ? \count(file($file)) : 0;
    }

    private function mailpitCount(): int
    {
        $output = $this->exec(['ddev', 'exec', 'curl', '-s', 'http://localhost:8025/api/v1/messages'], null, $exit);

        return (int) (json_decode($output, true)['messages_count'] ?? -1);
    }

    private function contaoVersion(): string
    {
        $output = $this->exec(['ddev', 'composer', 'show', 'contao/core-bundle'], null, $exit);
        preg_match('/^versions\s*:\s*\*\s*v?(\d+\.\d+)/m', $output, $m);

        return $m[1] ?? '';
    }

    private function dir(): string
    {
        return (string) getenv('ACLI_DDEV');
    }
}
