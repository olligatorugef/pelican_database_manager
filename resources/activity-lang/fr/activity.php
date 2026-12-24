<?php

// Merged into the panel's activity.php, which the activity log translates its entries with.
return [
    'server' => [
        'database-manager' => [
            'query' => 'A exécuté <b>:count</b> requête(s) SQL de modification sur <b>:database</b>',
            'import' => 'A importé <b>:file</b> dans <b>:database</b>',
            'export' => 'A exporté <b>:database</b> (:format)',
            'table' => [
                'create' => 'A créé la table <b>:table</b> dans <b>:database</b>',
                'rename' => 'A renommé la table <b>:table</b> en <b>:to</b> dans <b>:database</b>',
                'duplicate' => 'A copié la table <b>:table</b> vers <b>:to</b> dans <b>:database</b>',
                'truncate' => 'A vidé la table <b>:table</b> dans <b>:database</b>',
                'drop' => 'A supprimé la table <b>:table</b> dans <b>:database</b>',
            ],
            'structure' => 'A modifié la structure de <b>:table</b> dans <b>:database</b>',
            'row' => [
                'insert' => 'A inséré une ligne dans <b>:table</b> (<b>:database</b>)',
                'update' => 'A modifié une ligne de <b>:table</b> (<b>:database</b>)',
                'delete' => 'A supprimé des lignes de <b>:table</b> (<b>:database</b>)',
            ],
        ],
    ],
];
