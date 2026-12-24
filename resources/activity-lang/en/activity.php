<?php

// Merged into the panel's activity.php, which the activity log translates its entries with.
return [
    'server' => [
        'database-manager' => [
            'query' => 'Ran <b>:count</b> changing SQL statement(s) on <b>:database</b>',
            'import' => 'Imported <b>:file</b> into <b>:database</b>',
            'export' => 'Exported <b>:database</b> (:format)',
            'table' => [
                'create' => 'Created table <b>:table</b> in <b>:database</b>',
                'rename' => 'Renamed table <b>:table</b> to <b>:to</b> in <b>:database</b>',
                'duplicate' => 'Copied table <b>:table</b> to <b>:to</b> in <b>:database</b>',
                'truncate' => 'Emptied table <b>:table</b> in <b>:database</b>',
                'drop' => 'Deleted table <b>:table</b> in <b>:database</b>',
            ],
            'structure' => 'Changed the structure of <b>:table</b> in <b>:database</b>',
            'row' => [
                'insert' => 'Inserted a row into <b>:table</b> (<b>:database</b>)',
                'update' => 'Edited a row of <b>:table</b> (<b>:database</b>)',
                'delete' => 'Deleted row(s) of <b>:table</b> (<b>:database</b>)',
            ],
        ],
    ],
];
