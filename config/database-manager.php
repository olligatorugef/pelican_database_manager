<?php

return [
    // Rows shown per page in the data browser (choices offered to the user).
    'page_sizes' => [25, 50, 100, 250],

    // Maximum rows returned by one statement in the SQL console.
    'max_result_rows' => (int) env('DATABASE_MANAGER_MAX_RESULT_ROWS', 1000),

    // Longest a SELECT may run, in seconds (MySQL max_execution_time; 0 = no limit).
    'query_timeout' => (int) env('DATABASE_MANAGER_QUERY_TIMEOUT', 30),

    // Seconds to wait when connecting to the database host.
    'connect_timeout' => (int) env('DATABASE_MANAGER_CONNECT_TIMEOUT', 5),

    // Largest file accepted by the import, in megabytes.
    'max_import_mb' => (int) env('DATABASE_MANAGER_MAX_IMPORT_MB', 64),

    // Longest text shown in a cell of the data browser before it is cut.
    'cell_preview_chars' => 120,

    // Statements kept in each user's SQL history.
    'history_size' => 30,
];
