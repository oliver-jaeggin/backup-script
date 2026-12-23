# Backup Script

Create and download a backup of your website or application directly in the browser.

## Features

- Creates a TAR archive of all files in the document root
- The TAR is packed in slices over several short requests (about 100 MB or 25 seconds each), so large backups survive webhosts with a strict execution time limit; the page continues automatically and an unfinished backup can be resumed
- Creates a dump of the database (MySQL/MariaDB) if one is configured
- Combines both files into a ZIP archive and offers it for download
- Optional **save disk space mode**: skips the intermediate TAR file and packs the files (including the database dump) directly into the ZIP – for webhosts with little disk space
- Large downloads work on LiteSpeed hosting as well: the ZIP is handed to the webserver, which sends it directly from disk instead of through PHP (no HTTP 413 "file too large" errors)
- Password protected: every action requires login, backups are not accessible directly
- The directory of the script itself (including its configuration) is excluded from the backup
- Uses shell commands (`tar`, `mysqldump`/`mariadb-dump`) when available, otherwise pure PHP (`PharData`, `mysqli`)
- Lightweight single file script and easy setup

## Requirements

- PHP 8.0 or newer, with the `mysqli` extension (only needed when you use a database)
- Apache or LiteSpeed: the script creates a `.htaccess` file that blocks direct access to its configuration and backup files. Without `.htaccess` support the backup files are still protected by random names, but you should secure the directory yourself
- The `exec()` function enabled in PHP (recommended, see note below)

## Installation

1. Download the repository.
2. Extract the archive on your computer and rename the extracted folder to `backup-script`.
3. Upload the folder into the root folder of your application.

> The script works as well if you place it in a subfolder, for example `your-domain.tld/my/subfolder/backup-script`.

4. Start the setup by opening `your-domain.tld/backup-script` in your browser. If you uploaded it in a subfolder, complete the path accordingly.

## Configuration

The first time you open the script, a setup form is shown. You need to provide:

- **Site name**: used for the backup file names (letters, digits, `-` and `_`, max. 40 characters)
- **Password**: at least 12 characters, required for every login and download. It is stored as a hash in `config.php`
- **Database credentials** (optional): database name, user, password and host. The host may include a port, e.g. `localhost:3307`
- **Save disk space mode** (optional): for webhosts with little disk space. The intermediate TAR file is skipped and the files (including the database dump) are packed directly into the ZIP. This setting cannot be changed later without deleting `config.php` and running the setup again

The setup creates the `config.php` file with mode `0600`. Keep this file private: it contains the password hash and, if configured, the database password in plain text. Delete `config.php` to run the setup again. Configurations created by older versions of this script are detected and must be recreated.

> Note: the performance is much better using shell commands. If your webhosting offers access please enable the `exec()` function in your PHP settings before starting the configuration. The available tools (`tar`, `mysqldump`/`mariadb-dump`) and the database server type are detected automatically before every backup.

## Create a backup

After the setup you are logged in and can create the first backup. To start a new backup just call the script again, e.g. `your-domain.tld/backup-script`.

**Normal mode (default)**

1. **Step 1 – Files**: creates a TAR archive of all files in the document root. The archive is packed in slices: every request packs as many files as fit into about 100 MB or 25 seconds (whichever comes first) and the page continues with the next slice automatically. This keeps every single request short enough for webhosts that kill long running PHP processes. If the page is closed or the connection is lost, the unfinished backup can be continued from the start page. Files that are deleted while the backup runs (e.g. cache files) are skipped with a warning instead of aborting it. Every `tar` run is additionally wrapped in a time limit when the server provides the `timeout` program, and slices that the server kills are rolled back and retried with a smaller portion automatically; after repeated kills the backup reports a clear error instead of looping. When the host's `tar` cannot append to an archive (the script tests this automatically), or when file names contain line breaks, the archive is created in one run instead
2. **Step 2 – Database**: creates a dump of the database (skipped when no database is configured)
3. **Step 3 – ZIP**: combines the files into a ZIP archive
4. **Step 4 – Cleanup**: provides the download link and deletes all files from the server afterwards

**Save disk space mode** (enabled during the setup)

The intermediate TAR file is skipped, so the backup needs one step less:

- **With database**: step 1 creates the database dump, step 2 packs the files and the dump directly into the ZIP, step 3 provides the download and cleans up
- **Without database**: step 1 packs the files directly into the ZIP, step 2 provides the download and cleans up

The ZIP of the save disk space mode contains the same files with the same names as the normal mode (the TAR archive and the dump are not part of it), so it restores the same directory structure.

The login expires after 30 minutes of inactivity. If you abandon a backup before the last step, the leftover files are removed automatically when you complete the next backup.

## Download

The ZIP is delivered only after login. How the bytes reach the browser depends on the server:

- **LiteSpeed**: the script hands the file to the webserver (internal redirect via the `X-LiteSpeed-Location` header), which sends it directly from disk. This bypasses the PHP response size limits of LiteSpeed hosting that would otherwise reject large downloads with HTTP 413. The file itself stays unreachable directly: the generated `.htaccess` blocks direct hits on backup archives while the internal redirect still works.
- **Apache and everything else**: the file is streamed in chunks through PHP, so even very large downloads never fill the server memory. The transfer stops as soon as the browser cancels the download.

## Security

- Every action requires login; the password is stored as a bcrypt hash, never in plain text
- All requests that change something are POST requests protected by a CSRF token
- Backup files get a random name and can only be downloaded through the script after login
- A generated `.htaccess` blocks direct access to `config.php`, backups, log and credential files; the rules adapt to Apache or LiteSpeed and are rewritten automatically when the server type changes
- Database credentials are passed to `mysqldump`/`mariadb-dump` in a temporary option file, never on the command line
- The script's own directory is excluded from the file archive, so `config.php` is never part of a backup