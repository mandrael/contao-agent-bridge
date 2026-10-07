<?php

declare(strict_types=1);

// OAuth-Freigaben (Grants) am MCP-Endpunkt: nur SQL-Schema, kein Backend-Modul.
$GLOBALS['TL_DCA']['tl_agent_bridge_oauth'] = [
    'config' => [
        'sql' => [
            'keys' => [
                'id' => 'primary',
                'grant_id' => 'unique',
            ],
        ],
    ],
    'fields' => [
        'id' => ['sql' => 'int(10) unsigned NOT NULL auto_increment'],
        'grant_id' => ['sql' => "char(32) NOT NULL default ''"],
        'client_id' => ['sql' => "varchar(255) NOT NULL default ''"],
        'client_name' => ['sql' => "varchar(255) NOT NULL default ''"],
        'operator' => ['sql' => "varchar(64) NOT NULL default ''"],
        'user_id' => ['sql' => 'int(10) unsigned NOT NULL default 0'],
        'username' => ['sql' => "varchar(64) NOT NULL default ''"],
        'scopes' => ['sql' => "varchar(255) NOT NULL default ''"],
        'resource' => ['sql' => "varchar(255) NOT NULL default ''"],
        'created' => ['sql' => 'int(10) unsigned NOT NULL default 0'],
        'expires' => ['sql' => 'int(10) unsigned NOT NULL default 0'],
        'last_used' => ['sql' => 'int(10) unsigned NOT NULL default 0'],
        'revoked' => ['sql' => "char(1) NOT NULL default ''"],
    ],
];
