<?php

declare(strict_types=1);

// Codes, Access- und Refresh-Tokens der OAuth-Grants: nur SHA-256 der league-Kennung, nie Klartext.
$GLOBALS['TL_DCA']['tl_agent_bridge_oauth_token'] = [
    'config' => [
        'sql' => [
            'keys' => [
                'id' => 'primary',
                'token_hash' => 'unique',
                'grant_id' => 'index',
            ],
        ],
    ],
    'fields' => [
        'id' => ['sql' => 'int(10) unsigned NOT NULL auto_increment'],
        // code, access, refresh
        'kind' => ['sql' => "varchar(8) NOT NULL default ''"],
        'token_hash' => ['sql' => "char(64) NOT NULL default ''"],
        'grant_id' => ['sql' => "char(32) NOT NULL default ''"],
        'expires' => ['sql' => 'int(10) unsigned NOT NULL default 0'],
        'revoked' => ['sql' => "char(1) NOT NULL default ''"],
    ],
];
