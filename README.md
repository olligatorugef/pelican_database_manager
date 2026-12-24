<h1 align="center">Database Manager for Pelican Panel</h1>

<p align="center"><b>Manage your server databases right in the panel. No phpMyAdmin, no Adminer, nothing to install.</b><br>
Browse and edit rows, change tables, columns, indexes and foreign keys, run SQL, import and export.</p>

<p align="center">
  <a href="README.fr.md">Français</a> ·
  <a href="#install">Install</a> ·
  <a href="#features">Features</a> ·
  <a href="#security">Security</a>
</p>

---

Each server gets a **Database Manager** page next to *Databases*. It only shows once the server has at least one database.

## Features

**Tables**
- List of tables and views with rows, size, engine, collation and last update; search and sort.
- Create a table with its columns (type, length, default, NULL, AUTO_INCREMENT, primary key), engine and collation.
- Rename, duplicate (with or without rows), optimize, check, empty (TRUNCATE) and delete, one by one or in bulk.
- See the `CREATE` statement of any table.

**Data**
- Paginated browser (25 to 250 rows), sort on any column, search in every column, free `WHERE` filter.
- Insert, edit, duplicate and delete rows, bulk delete. The form follows the column types: lists for ENUM and SET, text areas for TEXT and JSON, NULL boxes, defaults shown.
- Rows are found by their primary key (or a unique index): editing never touches another row.
- Binary values shown as hex and left untouched, long texts cut in the list and shown in full on demand.

**Structure**
- Columns with type, NULL, default, extra, key and comment.
- Add, edit, move (FIRST / AFTER) and delete columns.
- Indexes: add INDEX, UNIQUE, FULLTEXT or PRIMARY KEY, delete.
- Foreign keys: add with ON DELETE / ON UPDATE rules, delete, jump to the referenced table.

**SQL console**
- Editor with SQL highlighting, Ctrl + Enter to run.
- Several statements at once, split like the mysql client does (quotes, comments and `DELIMITER` for triggers and procedures).
- Result grid for each statement, rows changed, new id, time taken, errors under the statement that failed.
- Ready-made snippets (SELECT, INSERT, UPDATE, DELETE, COUNT, CREATE) and a history per database.

**Import and export**
- Import `.sql` and `.sql.gz` dumps (phpMyAdmin, mysqldump, Adminer…), or a CSV file into a table (separator detected, header line).
- Export the whole database or chosen tables as SQL (structure, data, DROP IF EXISTS, triggers), or one table as CSV or JSON, optionally gzipped. Exports are streamed: size does not matter.

**Info**
- Server version, size of data and indexes, collation, connection details, privileges, triggers, procedures and running queries.

Every change is written to the server's **activity log**. English and French included.

## Security

- Every query runs with **the database's own MySQL user**, never with the host's admin account. MySQL itself keeps each query inside that database, whatever is typed.
- The page needs the **View databases** and **View database password** permissions: someone who can see the password could already connect with any client.
- Without **Update databases**, everything is read-only: no editing buttons, and only reading statements (SELECT, SHOW, EXPLAIN…) are accepted in the console.
- Export links are signed, expire after 5 minutes and only work for the user they were made for.
- Dumps that try to switch database (`USE`, `CREATE DATABASE`) are kept in the selected one.

## Install

1. In the panel: **Admin → Plugins → Import**, and give the zip of a release (or this repository's URL).
2. Enable the plugin. The page appears in every server that has a database.

The database host must accept connections from the panel for the database user (the database's *Connections from* setting, `%` by default).

## Settings

In `config/database-manager.php` or the `.env` file:

| Setting | Default | |
| --- | --- | --- |
| `DATABASE_MANAGER_MAX_RESULT_ROWS` | 1000 | Rows returned by one statement in the console |
| `DATABASE_MANAGER_QUERY_TIMEOUT` | 30 | Longest a SELECT may run, in seconds (0 = no limit) |
| `DATABASE_MANAGER_CONNECT_TIMEOUT` | 5 | Seconds to wait for the database host |
| `DATABASE_MANAGER_MAX_IMPORT_MB` | 64 | Largest import (PHP's upload limit also applies) |

## License

MIT
