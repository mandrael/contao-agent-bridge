<?php

declare(strict_types=1);

// MCP-Zugangsschlüssel: nur das SQL-Schema (contao:migrate legt die Tabelle an), kein Backend-Modul. Verwaltet wird sie
// ausschließlich über agent:mcp:token; der Klartext des Schlüssels wird nie gespeichert.
$GLOBALS['TL_DCA']['tl_agent_bridge_token'] = [
    'config' => [
        'sql' => [
            'keys' => [
                'id' => 'primary',
                'token_hash' => 'unique',
            ],
        ],
    ],
    'fields' => [
        'id' => ['sql' => 'int(10) unsigned NOT NULL auto_increment'],
        'operator' => ['sql' => "varchar(64) NOT NULL default ''"],
        // Backend-Benutzer, auf den das Etikett bei create zeigte (ID und Name wie tl_user); 0/leer = Altzeile, abgelehnt
        'user_id' => ['sql' => 'int(10) unsigned NOT NULL default 0'],
        'username' => ['sql' => "varchar(64) NOT NULL default ''"],
        'token_hash' => ['sql' => "char(64) NOT NULL default ''"],
        'prefix' => ['sql' => "varchar(16) NOT NULL default ''"],
        // Ablauf als Unix-Zeitstempel (UTC)
        'expires' => ['sql' => 'int(10) unsigned NOT NULL default 0'],
        'revoked' => ['sql' => "char(1) NOT NULL default ''"],
        'last_used' => ['sql' => 'int(10) unsigned NOT NULL default 0'],
        'created' => ['sql' => 'int(10) unsigned NOT NULL default 0'],
    ],
];
