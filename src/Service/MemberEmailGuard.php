<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Service;

use Contao\CoreBundle\Framework\ContaoFramework;
use Doctrine\DBAL\Connection;
use Mandrael\ContaoAgentBridgeBundle\AgentException;

/**
 * mandrael/contao-confirm-member-email-change (docs/recherche/eigene-bundles-messung-2026-10-04.md, Abschnitt 6):
 *
 * - (a) Ein offener Bestätigungslink (tl_opt_in, Präfix „email“) schreibt beim Einlösen seine Adresse über jede spätere
 *   Korrektur; ein gültiger Sicherheitsanker (emailChangeAnchor*) setzt beim Widerruf die alte Adresse zurück. Eine
 *   E-Mail-Änderung solange eins davon offen ist, ginge still verloren: ohne --force Konflikt.
 * - (b) Mit dem Schalter memberEmailAsUsername setzt der onsubmit_callback des Bundles (UsernameSyncListener) bei jedem
 *   Speichern den Anmeldenamen auf die E-Mail-Adresse, auch wenn das E-Mail-Feld nicht gesendet wurde. Vergleich vor/nach
 *   in derselben Transaktion; der Probelauf (ohne onsubmit) nennt es nur als Möglichkeit.
 *
 * Aktiv nur, wenn die DCA von tl_member die Felder des Bundles kennt bzw. seine Klassen geladen werden können.
 */
class MemberEmailGuard
{
    // Klassen des Bundles als Text: es ist keine Abhängigkeit der Bridge.
    private const POLICY = 'Mandrael\ContaoConfirmMemberEmailChangeBundle\EmailAsUsername\EmailAsUsernamePolicy';

    private const CANONICAL = 'Mandrael\ContaoConfirmMemberEmailChangeBundle\EmailAsUsername\CanonicalUsername';

    public function __construct(
        private readonly Connection $connection,
        private readonly ContaoFramework $framework,
    ) {
    }

    public function active(string $table): bool
    {
        return MemberGuard::MEMBER === $table && isset($GLOBALS['TL_DCA'][MemberGuard::MEMBER]['fields']['emailChangeAnchorHash']);
    }

    /**
     * (a) E-Mail-Änderung bei offenem Bestätigungslink oder gültigem Sicherheitsanker nur mit --force.
     *
     * @param array<string, mixed> $before Zeile unter Sperre
     * @param array<string, mixed> $submit Werte, die Contao speichern wird (nur geänderte)
     */
    public function assertNoPendingChange(string $table, array $before, array $submit, bool $force): void
    {
        if ($force || !$this->active($table) || !\array_key_exists('email', $submit) || (string) $submit['email'] === (string) ($before['email'] ?? '')) {
            return;
        }

        $id = (int) $before['id'];
        $links = (int) $this->connection->fetchOne(
            "SELECT COUNT(*) FROM tl_opt_in o JOIN tl_opt_in_related r ON r.pid = o.id AND r.relTable = 'tl_member' AND r.relId = ? WHERE o.token LIKE 'email-%' AND o.confirmedOn = 0 AND o.invalidatedThrough = '' AND o.createdOn > ?",
            // Wie ConfirmEmailChangeController und OptInToken::isValid(): strtotime('-24 hours'), nicht 86400 s (Zeitumstellung).
            [$id, strtotime('-24 hours')],
        );
        // Wie EmailChangeAnchorPolicy::hasValidAnchor().
        $anchor = '' !== (string) ($before['emailChangeAnchorHash'] ?? '') && (int) ($before['emailChangeAnchorExpires'] ?? 0) > time();

        if (0 === $links && !$anchor) {
            return;
        }

        $fields = (0 < $links ? ['confirmation_links' => (string) $links] : []) + ($anchor ? ['revoke_anchor' => 'active'] : []);

        throw new AgentException('conflict', \sprintf('Member %d has %s (contao-confirm-member-email-change); it would later overwrite this e-mail change. Pass --force only if a human explicitly accepts it.', $id, implode(' and ', array_filter([0 < $links ? 'an open e-mail confirmation link' : null, $anchor ? 'a valid revoke link to its previous address' : null]))), $fields);
    }

    /**
     * (b) Probelauf: Schalter an und die gespeicherte E-Mail-Adresse ergibt einen anderen Anmeldenamen. Ob das Bundle
     * die Adresse annimmt (Kollision), prüft erst der echte Lauf.
     *
     * @param array<string, mixed> $before
     * @param array<string, mixed> $submit
     */
    public function usernameMayChange(string $table, array $before, array $submit): bool
    {
        if (!$this->switchOn($table)) {
            return false;
        }

        $email = trim((string) ($submit['email'] ?? $before['email'] ?? ''));
        $canonical = self::CANONICAL;

        return '' !== $email && $canonical::normalize($email) !== (string) ($submit['username'] ?? $before['username'] ?? '');
    }

    /**
     * (b) Nach dem Speichern: hat der onsubmit_callback den Anmeldenamen geändert? Beim Bearbeiten ohne --force Konflikt
     * (die Transaktion rollt zurück, das Bundle schreibt nur in die Datenbank); beim Anlegen nur Meldung.
     *
     * @param array<string, mixed> $before
     * @param array<string, mixed> $submit
     * @param array<string, mixed> $after
     *
     * @return array<string, mixed> Einträge für side_effects
     */
    public function usernameEffect(string $table, int $id, array $before, array $submit, array $after, bool $create, bool $force): array
    {
        // Wie usernameMayChange(): nur mit Schalter; sonst hätte nicht dieses Bundle den Namen geändert.
        if (!$this->switchOn($table) || (string) ($after['username'] ?? '') === (string) ($submit['username'] ?? $before['username'] ?? '')) {
            return [];
        }

        if (!$create && !$force) {
            throw new AgentException('conflict', \sprintf('Saving member %d changes its login name (tl_member.username) to its e-mail address (contao-confirm-member-email-change, setting "e-mail as username"); the member then logs in with the e-mail address. Pass --force only if a human explicitly accepts it.', $id), ['username' => 'changed']);
        }

        return ['username_changed' => true];
    }

    private function switchOn(string $table): bool
    {
        if (!$this->active($table) || !class_exists(self::POLICY) || !class_exists(self::CANONICAL)) {
            return false;
        }

        $policy = self::POLICY;

        return (bool) (new $policy($this->framework))->isEnabled();
    }
}
