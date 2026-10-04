<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Backend;

use Contao\BackendUser;
use Contao\CoreBundle\Csrf\ContaoCsrfTokenManager;
use Contao\CoreBundle\Csrf\MemoryTokenStorage;
use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\CoreBundle\Routing\ScopeMatcher;
use Contao\CoreBundle\Session\Attribute\ArrayAttributeBag;
use Contao\CoreBundle\Util\LocaleUtil;
use Mandrael\ContaoAgentBridgeBundle\AgentException;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\AccountStatusException;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\UserCheckerInterface;
use Symfony\Component\Security\Core\User\UserProviderInterface;

/**
 * Baut im Konsolenprozess einen Backend-Request nach, wie ihn DC_Table erwartet: Main-Request mit
 * _scope=backend, Session mit den Contao-Bags und angemeldetem Backend-User.
 *
 * Nur in genau diesem Zustand entscheidet Contao Rechte mit seiner eigenen Strategie (ContaoStrategy);
 * sonst gibt der DefaultDataContainerVoter alles frei. enter() prüft das deshalb und bricht sonst ab.
 * Ein Konsolenprozess betritt den Backend-Kontext genau einmal.
 */
class BackendContext
{
    private const PREFERRED_MODULES = ['tl_member' => 'member'];

    /**
     * @param array<string, string> $operators Operator-Etikett => Benutzername in tl_user (serverseitig konfiguriert)
     */
    public function __construct(
        private readonly RequestStack $requestStack,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly Security $security,
        private readonly ContaoFramework $framework,
        private readonly UserProviderInterface $userProvider,
        private readonly UserCheckerInterface $userChecker,
        private readonly ScopeMatcher $scopeMatcher,
        private readonly ContaoCsrfTokenManager $csrfTokenManager,
        private readonly MemoryTokenStorage $csrfTokenStorage,
        private readonly array $operators,
    ) {
    }

    /**
     * @return string Benutzername in tl_user
     */
    public function assertOperator(string $operator): string
    {
        return $this->operators[$operator] ?? throw new AgentException('denied', \sprintf('Operator "%s" is not allowed (agent_bridge.operators).', $operator));
    }

    /**
     * @param array<string, string|int> $query Backend-Query, z. B. do, table, act, id
     */
    public function enter(string $operator, array $query): Request
    {
        $username = $this->assertOperator($operator);

        if (null !== $this->requestStack->getCurrentRequest()) {
            throw new \LogicException('The request stack is not empty; the backend context can only be entered once per process.');
        }

        // Im Backend kommt das CSRF-Token aus dem Cookie; hier erzeugt der Prozess selbst ein gültiges (create, cut, delete …).
        $this->csrfTokenStorage->initialize([]);
        $query['rt'] = $this->csrfTokenManager->getDefaultTokenValue();

        $request = Request::create('http://localhost/contao?'.http_build_query($query), 'POST', [], [], [], ['HTTP_USER_AGENT' => 'contao-agent-bridge/'.$operator]);
        $request->attributes->set('_scope', 'backend');
        $request->attributes->set('_route', 'contao_backend');

        $session = new Session(new MockArraySessionStorage());

        foreach (['contao_backend' => '_contao_be_attributes', 'contao_frontend' => '_contao_fe_attributes'] as $name => $storageKey) {
            $bag = new ArrayAttributeBag($storageKey);
            $bag->setName($name);
            $session->registerBag($bag);
        }

        $request->setSession($session);
        $this->requestStack->push($request);

        try {
            $user = $this->userProvider->loadUserByIdentifier($username);
            $this->userChecker->checkPreAuth($user);
        } catch (UserNotFoundException|AccountStatusException $e) {
            throw new AgentException('denied', \sprintf('Backend user of operator "%s" is not usable: %s', $operator, $e->getMessage()));
        }

        $this->tokenStorage->setToken(new UsernamePasswordToken($user, 'contao_backend', $user->getRoles()));
        $this->framework->initialize();

        // Meldungen und Labels wie im Backend in der Sprache des Benutzers.
        if ($user instanceof BackendUser && $user->language) {
            $request->setLocale($user->language);
            $GLOBALS['TL_LANGUAGE'] = LocaleUtil::formatAsLanguageTag($user->language);
        }

        // Fail-closed: ohne Contao-Firewall-Kontext würden alle DataContainer-Rechte freigegeben.
        if (
            $this->requestStack->getMainRequest() !== $request
            || !$this->scopeMatcher->isBackendRequest($request)
            || 'contao_backend' !== $this->security->getFirewallConfig($request)?->getContext()
            || !$this->security->getUser() instanceof BackendUser
        ) {
            throw new AgentException('denied', 'The backend security context could not be established.');
        }

        return $request;
    }

    /**
     * Backend-Modul (do) zur Tabelle; bei Inhaltselementen entscheidet die Elterntabelle (article, news, calendar …).
     * BE_MOD ist erst nach der Initialisierung des Frameworks bekannt.
     */
    public function moduleFor(string $table, string|null $ptable): string
    {
        // Mehrere Module für dieselbe Tabelle: das des Kerns, sonst gewönne das erste in BE_MOD (contao-member-directory
        // hängt „member_directory“ mit eigener Palette und Antragsregeln in den Bereich content, vor accounts.member).
        $preferred = self::PREFERRED_MODULES[$table] ?? null;

        foreach ($GLOBALS['BE_MOD'] ?? [] as $modules) {
            if (null !== $preferred && \in_array($table, $modules[$preferred]['tables'] ?? [], true)) {
                return $preferred;
            }
        }

        foreach ($GLOBALS['BE_MOD'] ?? [] as $modules) {
            foreach ($modules as $name => $module) {
                $tables = $module['tables'] ?? [];

                if (\in_array($table, $tables, true) && (!$ptable || $ptable === $table || \in_array($ptable, $tables, true))) {
                    return (string) $name;
                }
            }
        }

        throw new AgentException('invalid_input', \sprintf('No backend module edits table "%s"%s.', $table, $ptable ? ' with parent table "'.$ptable.'"' : ''));
    }

    /**
     * Folgeaktion im selben Backend-Kontext (z. B. edit nach create): Query und QUERY_STRING umstellen, aus dem
     * Contao u. a. die Bearbeitungs-URL der Version bildet. null entfernt einen Parameter.
     *
     * @param array<string, string|int|null> $changes
     */
    public function switchQuery(Request $request, array $changes): void
    {
        // Werte als Text wie aus einer URL; Contao vergleicht IDs teils strikt mit Texten (new_records).
        $query = array_map(strval(...), array_filter(array_replace($request->query->all(), $changes), static fn ($value) => null !== $value));

        $request->query->replace($query);
        $request->server->set('QUERY_STRING', http_build_query($query));
    }
}
