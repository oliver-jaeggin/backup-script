<?php
/**
 * Backup script: creates an archive of all files and a database dump and offers it as ZIP download.
 *
 * Security notes:
 * - Every action needs a login. The password is set during the setup and stored as hash in config.php.
 * - Every action that changes something is a POST request protected by a CSRF token.
 * - Backup files get a random name and are only downloadable through this script after login.
 * - A .htaccess file blocks direct access to config.php, backups and log files.
 * - The directory of this script is excluded from the file backup, so config.php
 *   (which contains the database password) is never part of an archive.
 */

const CONFIG_FILE = __DIR__ . '/config.php';
const SESSION_IDLE_TIMEOUT = 1800; // seconds
const MIN_PASSWORD_LENGTH = 12;

// tar and the database dump can run for several minutes: raise PHP's time
// limit. The @ suppresses the warning on hosts where set_time_limit() is restricted.
@set_time_limit(300);

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

/** Escape a value for HTML output */
function h($value): string {
  return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Read a string value from $_POST, ignoring arrays and other types */
function post_value(string $key, bool $trim = true): string {
  if(!isset($_POST[$key]) || !is_string($_POST[$key])) {
    return '';
  }
  return $trim ? trim($_POST[$key]) : $_POST[$key];
}

function has_control_chars(string $value): bool {
  return preg_match('/[\x00-\x1F\x7F]/', $value) === 1;
}

function csrf_token(): string {
  if(empty($_SESSION['csrf']) || !is_string($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
  }
  return $_SESSION['csrf'];
}

function csrf_valid(): bool {
  $token = post_value('csrf');
  return $token !== '' && hash_equals(csrf_token(), $token);
}

function csrf_field(): string {
  return '<input type="hidden" name="csrf" value="'. h(csrf_token()) .'">';
}

/** Post/Redirect/Get: reload the script with a plain GET request */
function redirect_self(): void {
  header('Location: index.php', true, 303);
  exit;
}

/** Check on the server whether shell commands can be executed */
/**
 * Check on the server whether shell commands can be executed with exec().
 * Only exec() is needed; a test command is run because a callable exec() does not guarantee a working shell.
 * Returns [bool available, string reason if not available]
 */
function shell_status(): array {
  // PHP 8 removes disabled functions completely, PHP 7 keeps them callable but listed in disable_functions
  $disabled_functions = array_map('strtolower', array_map('trim', explode(',', (string) ini_get('disable_functions'))));
  if(!function_exists('exec') || !is_callable('exec') || in_array('exec', $disabled_functions, true)) {
    return [false, 'The PHP function exec() is disabled (disable_functions). Enable exec() in the PHP settings of your hosting to use the faster shell commands.'];
  }
  $output = [];
  $exit_code = -1;
  @exec('echo bkp_shell_ok 2>&1', $output, $exit_code);
  if($exit_code !== 0 || trim(implode('', $output)) !== 'bkp_shell_ok') {
    return [false, 'exec() is enabled, but running a test command failed (exit code '. (int) $exit_code .').'];
  }
  return [true, ''];
}

/**
 * Find the absolute path of the first available program.
 * The PATH of PHP processes (e.g. LiteSpeed LSAPI) is often incomplete, so the usual directories are added.
 */
function find_binary(array $names): string {
  foreach($names as $name) {
    $output = [];
    $exit_code = -1;
    @exec('PATH=/usr/local/bin:/usr/bin:/bin:"$PATH"; command -v '. escapeshellarg($name) .' 2>/dev/null', $output, $exit_code);
    $path = isset($output[0]) ? trim($output[0]) : '';
    if($exit_code === 0 && $path !== '' && $path[0] === '/') {
      return $path;
    }
  }
  return '';
}

/** Check whether a tar binary is GNU tar (needed for --index-file) */
function is_gnu_tar(string $tar_bin): bool {
  $output = [];
  $exit_code = -1;
  @exec(escapeshellarg($tar_bin) .' --version 2>&1', $output, $exit_code);
  return $exit_code === 0 && stripos(implode("\n", $output), 'GNU tar') !== false;
}

/**
 * Detect whether the database server runs MariaDB or MySQL.
 * Returns ['type' => 'mariadb'|'mysql'|'', 'version' => string, 'error' => string]
 */
function detect_db_server(string $host, string $user, string $password, string $name): array {
  if(!class_exists('mysqli')) {
    return ['type' => '', 'version' => '', 'error' => 'The PHP extension mysqli is not available.'];
  }
  // Optional port in the host name, e.g. "localhost:3307"
  $port = null;
  if(preg_match('/^(.+):(\d{1,5})$/', $host, $matches)) {
    $host = $matches[1];
    $port = (int) $matches[2];
  }

  // Report errors as return values instead of exceptions to show the real reason
  mysqli_report(MYSQLI_REPORT_OFF);
  try {
    $db = mysqli_init();
    $db->options(MYSQLI_OPT_CONNECT_TIMEOUT, 5);
    if(!@$db->real_connect($host, $user, $password, $name, $port)) {
      return ['type' => '', 'version' => '', 'error' => 'Connection failed: '. (mysqli_connect_error() ?: 'unknown error')];
    }
    $version_info = (string) $db->server_info;
    $version = $version_info;
    $res = $db->query('SELECT VERSION(), @@version_comment');
    if($res !== false) {
      $row = $res->fetch_row();
      $version = (string) $row[0];
      $version_info .= ' '. $row[0] .' '. $row[1];
      $res->free();
    }
    $db->close();
    return [
      'type'    => stripos($version_info, 'mariadb') !== false ? 'mariadb' : 'mysql',
      'version' => $version,
      'error'   => '',
    ];
  }
  catch(Throwable $e) {
    return ['type' => '', 'version' => '', 'error' => $e->getMessage()];
  }
  finally {
    // Same behaviour on all PHP versions (default since PHP 8.1): errors throw exceptions
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
  }
}

/** True when the webserver is LiteSpeed, which serves files itself (X-LiteSpeed-Location) */
function is_litespeed(): bool {
  return stripos((string) ($_SERVER['SERVER_SOFTWARE'] ?? ''), 'litespeed') !== false;
}

/**
 * URI of a file under the document root, for the X-LiteSpeed-Location header.
 * LiteSpeed only serves files inside the document root, so this returns null
 * when the file lives outside of it (or the document root is unknown): the
 * caller then falls back to streaming the file through PHP.
 */
function public_uri_for(string $absolute_path): ?string {
  $file = realpath($absolute_path);
  $doc_root = realpath((string) ($_SERVER['DOCUMENT_ROOT'] ?? ''));
  if($file === false || $doc_root === false || !str_starts_with($file, $doc_root . '/')) {
    return null;
  }
  $segments = explode('/', substr($file, strlen($doc_root) + 1));
  return '/' . implode('/', array_map('rawurlencode', $segments));
}

/** Reduce a file name to characters that are safe in the Content-Disposition header */
function safe_download_name(string $name): string {
  return (string) preg_replace('/[^A-Za-z0-9._-]/', '_', $name);
}

/**
 * Stream a file to the client in 256 KB chunks: large downloads are never
 * buffered in memory and an aborted connection is noticed early.
 */
function stream_file(string $absolute_path): void {
  $handle = @fopen($absolute_path, 'rb');
  if($handle === false) {
    return;
  }
  while(!feof($handle) && connection_status() === CONNECTION_NORMAL) {
    $chunk = fread($handle, 262144);
    if($chunk === false) {
      break;
    }
    echo $chunk;
    flush();
  }
  fclose($handle);
}

/**
 * Create (or rewrite) the .htaccess that blocks direct access to config.php,
 * backups and log files.
 *
 * The first line records the webserver the rules were written for. LiteSpeed
 * needs special rules for the backup archives (they are delivered by an
 * internal redirect, see the file itself), so the rules are replaced when the
 * script moves to another kind of server or an older version created the file.
 * A .htaccess that was not created by this script is never touched.
 */
function ensure_htaccess(): bool {
  $file = __DIR__ . '/.htaccess';
  $mode = is_litespeed() ? 'litespeed' : 'apache';
  if(is_file($file)) {
    $head = (string) file_get_contents($file, false, null, 0, 128);
    if(str_starts_with($head, '# backup-script: '. $mode)) {
      return true; // already written for this server type
    }
    if(!str_contains($head, 'backup script')) {
      return true; // foreign file: leave it to its owner
    }
    // Wrong server type or an old version: the rules are replaced below
  }

  if($mode === 'litespeed') {
    $rules = <<<'HTACCESS'
# backup-script: litespeed
# Created by the backup script: block direct access to configuration, backups and log files
<FilesMatch "(^config\.php|\.(log|txt|cnf))$">
  <IfModule mod_authz_core.c>
    Require all denied
  </IfModule>
  <IfModule !mod_authz_core.c>
    Order allow,deny
    Deny from all
  </IfModule>
</FilesMatch>

# The backup archives are delivered by the webserver itself (X-LiteSpeed-Location
# internal redirect from index.php?download=1), so a plain "deny" would break the
# download. These rules block only direct hits: %{ORG_REQ_URI} holds the URI of the
# original request, which is index.php for the redirect but the archive itself for
# a direct call (LiteSpeed-specific variable).
RewriteEngine On
RewriteCond %{ORG_REQ_URI} \.(tar|sql|zip)$ [NC]
RewriteRule .* - [R=403,F]

HTACCESS;
  }
  else {
    $rules = <<<'HTACCESS'
# backup-script: apache
# Created by the backup script: block direct access to configuration, backups and log files
<FilesMatch "(^config\.php|\.(tar|sql|zip|log|txt|cnf))$">
  <IfModule mod_authz_core.c>
    Require all denied
  </IfModule>
  <IfModule !mod_authz_core.c>
    Order allow,deny
    Deny from all
  </IfModule>
</FilesMatch>

HTACCESS;
  }
  return file_put_contents($file, $rules, LOCK_EX) !== false;
}

/** Paths of the backup in progress (stored in the session), or null if there is none */
function backup_paths(): ?array {
  $base = $_SESSION['bkp_base'] ?? '';
  if(!is_string($base) || !preg_match('/^\d{6}_bkp_[A-Za-z0-9_-]+_[a-f0-9]{32}$/', $base)) {
    return null;
  }
  $path = __DIR__ . '/' . $base;
  return [
    'base'     => $path,
    'tar'      => $path . '.tar',
    'sql'      => $path . '.sql',
    'zip'      => $path . '.zip',
    // Name shown to the user on download, without the random token
    'download' => substr($base, 0, -33),
  ];
}

/**
 * Path of the script's own directory relative to SITE_BASE_DIR, or '' if the
 * script does not live inside the backed-up directory. Used to keep config.php
 * (which contains the database password) out of the backups.
 */
function script_dir_relative(): string {
  $base_dir = rtrim(SITE_BASE_DIR, '/');
  $script_dir = realpath(__DIR__);
  if($base_dir === '' || $script_dir === false || !str_starts_with($script_dir, $base_dir . '/')) {
    return '';
  }
  return substr($script_dir, strlen($base_dir) + 1);
}

/** Delete the files of a backup, returns a list of errors */
function remove_backup_files(array $files): array {
  $errors = [];
  foreach(array_unique($files) as $file) {
    if(is_file($file) && !@unlink($file)) {
      $last_error = error_get_last();
      $errors[] = basename($file) .' ('. ($last_error ? $last_error['message'] : 'unknown error') .')';
    }
  }
  return $errors;
}

/**
 * Delete the files of the backup in progress and the leftovers of older or
 * unfinished backups. Shared by the cleanup step of both modes.
 * Returns a list of errors (empty on success).
 */
function cleanup_backup_files(array $paths): array {
  $cleanup_files = [$paths['zip'], $paths['tar'], $paths['sql']];

  // cleanup leftovers of older or unfinished backups (incl. file names of previous versions)
  foreach(['tar', 'sql', 'zip', 'txt', 'log', 'cnf'] as $extension) {
    $cleanup_files = array_merge($cleanup_files, glob(__DIR__ .'/*_bkp_*.'. $extension) ?: []);
  }
  // leftover self-test files of the chunked backup (a request killed mid-test)
  $cleanup_files = array_merge($cleanup_files, glob(__DIR__ .'/_bkp_st_*') ?: []);
  $cleanup_errors = remove_backup_files($cleanup_files);

  // cleanup log files of previous versions
  foreach(['error_tar', 'index_tar.txt', 'error_tar.log', 'error_mysqldump', 'error_mysqldump.log', 'error_mysqldump_stderr.log'] as $log_file) {
    if(file_exists(__DIR__ .'/'. $log_file)) {
      @unlink(__DIR__ .'/'. $log_file);
    }
  }
  return $cleanup_errors;
}

/** HTML of the cleanup result: the success message with the website link, or the error list */
function render_cleanup_result(array $cleanup_errors): string {
  if(!empty($cleanup_errors)) {
    return '<p>Error during deleting files, please check manually:<br>'. implode('<br>', array_map('h', $cleanup_errors)) .'</p>';
  }
  $html = SITE_HAS_DB == true
    ? '<p>Files and database dump deleted from server</p>'
    : '<p>Files deleted from server</p>';
  if(SITE_URL !== '') {
    $html .= '<a href="https://'. h(SITE_URL) .'/">Show website '. h(SITE_URL) .'</a>';
  }
  return $html;
}

/** Quote a value for a MySQL/MariaDB option file */
function option_file_value(string $value): string {
  // Inside double quotes the backslash is the escape character, so backslashes
  // and double quotes must both be escaped (backslashes first, then quotes)
  return '"'. str_replace(['\\', '"'], ['\\\\', '\"'], $value) .'"';
}

/**
 * Create the database dump (SQL file). Shared by the normal mode (database step)
 * and the save disk space mode (first step). Uses the dump binary when available,
 * otherwise a mysqli fallback writes the dump. Returns [bool success, string message].
 */
function create_database_dump(array $paths, string $dump_bin): array {
  $bkp_db = false;
  $msg_state_db = '';

  $file_name_db = $paths['sql'];
  if($dump_bin !== '') {
    // mariadb-dump or mysqldump, detected live (see above)
    $dump_cmd = basename($dump_bin);
    $log_file_db = $paths['base'] .'_dump.log';
    $stderr_file_db = $paths['base'] .'_dump_stderr.log';

    // Remove leftovers from previous runs so the result check can't be fooled
    @unlink($file_name_db);
    @unlink($log_file_db);
    @unlink($stderr_file_db);

    // Pass the credentials in an option file (mode 0600) instead of the command line,
    // so the password is neither visible in the process list nor able to inject commands
    $credentials_file = @tempnam(sys_get_temp_dir(), 'bkp');
    if($credentials_file === false) {
      $credentials_file = $paths['base'] .'_credentials.cnf';
    }
    $credentials = "[client]\n"
      .'user='. option_file_value(DB_USER) ."\n"
      .'password='. option_file_value(DB_PASSWORD) ."\n"
      // Optional port in the host name, e.g. "localhost:3307"
      . (preg_match('/^(.+):(\d{1,5})$/', DB_HOST, $host_parts)
        ? 'host='. option_file_value($host_parts[1]) ."\nport=". (int) $host_parts[2] ."\n"
        : 'host='. option_file_value(DB_HOST) ."\n");

    if(file_put_contents($credentials_file, $credentials, LOCK_EX) === false || !@chmod($credentials_file, 0600)) {
      @unlink($credentials_file);
      $bkp_db = false;
      $msg_state_db = 'Cannot create the temporary credentials file for "'. $dump_cmd .'".';
    }
    else {
      // --defaults-extra-file must be the first option
      $cmd_db = escapeshellarg($dump_bin)
        .' --defaults-extra-file='. escapeshellarg($credentials_file)
        .' --log-error='. escapeshellarg($log_file_db)
        .' --no-tablespaces'
        .' --result-file='. escapeshellarg($file_name_db)
        .' '. escapeshellarg(DB_NAME)
        .' 2> '. escapeshellarg($stderr_file_db);
      exec($cmd_db, $output_db, $exit_code);
      @unlink($credentials_file);

      $log_db = file_exists($log_file_db) ? trim(file_get_contents($log_file_db)) : '';
      // stderr captures shell-level problems, e.g. "command not found" when the dump binary is missing
      $stderr_db = file_exists($stderr_file_db) ? trim(file_get_contents($stderr_file_db)) : '';

      if($exit_code !== 0) {
        $bkp_db = false;
        $msg_state_db = 'The command "'. $dump_cmd .'" exited with code '. (int) $exit_code .'.<pre>'. h(trim($log_db ."\n". $stderr_db)) .'</pre>';
      }
      elseif(!file_exists($file_name_db) || filesize($file_name_db) === 0) {
        // e.g. the dump binary is not installed: no error log gets written, no dump file
        $bkp_db = false;
        $msg_state_db = 'The dump file is missing or empty. Check that "'. $dump_cmd .'" is installed and the database credentials are correct.<pre>'. h(trim($log_db ."\n". $stderr_db)) .'</pre>';
      }
      else {
        $bkp_db = true;
        $msg_state_db = 'Backup of database done ('. number_format(filesize($file_name_db)) .' bytes)';
      }
    }

    @unlink($log_file_db);
    @unlink($stderr_file_db);
  }
  else {
    // Check which configuration values are missing
    $missing_db_config = [];
    if(!defined('DB_NAME') || !DB_NAME) { $missing_db_config[] = 'DB_NAME'; }
    if(!defined('DB_HOST') || !DB_HOST) { $missing_db_config[] = 'DB_HOST'; }
    if(!defined('DB_USER') || !DB_USER) { $missing_db_config[] = 'DB_USER'; }
    if(!defined('DB_PASSWORD') || !DB_PASSWORD) { $missing_db_config[] = 'DB_PASSWORD'; }

    if(empty($missing_db_config)) {
      try {
        $mysqli = new mysqli(DB_HOST, DB_USER, DB_PASSWORD, DB_NAME);
        // Note: PHP >= 8.1 throws a mysqli_sql_exception on connection error
        $mysqli->set_charset('utf8');

        // get all tables
        $tables = array();
        $sql = "SHOW TABLES";
        $res = $mysqli->query($sql);
        if($res === false) {
          throw new RuntimeException('Query "'. $sql .'" failed: '. $mysqli->error);
        }
        while ($row = $res->fetch_row()) {
            $tables[] = $row[0];
        }
        $res->free();

        // get content for every table
        $sqlScript = "";
        foreach ($tables as $table) {

          // prepare SQLscript for creating table structure
          $query = "SHOW CREATE TABLE $table";
          $res = $mysqli->query($query);
          if($res === false) {
            throw new RuntimeException('Query "'. $query .'" failed: '. $mysqli->error);
          }
          $row = $res->fetch_row();

          $sqlScript .= "\n\n" . $row[1] . ";\n\n";
          $res->free();

          $query = "SELECT * FROM $table";
          $res = $mysqli->query($query);
          if($res === false) {
            throw new RuntimeException('Query "'. $query .'" failed: '. $mysqli->error);
          }

          $columnCount = mysqli_num_fields($res);

          // prepare SQLscript for dumping data for each table
          for ($i = 0; $i < $columnCount; $i ++) {
            while ($row = $res->fetch_row()) {
              $sqlScript .= "INSERT INTO $table VALUES(";
              for ($j = 0; $j < $columnCount; $j ++) {
                if (isset($row[$j])) {
                  $sqlScript .= '"' . addslashes($row[$j]) . '"';
                }
                else {
                  $sqlScript .= '""';
                }
                if ($j < ($columnCount - 1)) {
                  $sqlScript .= ',';
                }
              }
              $sqlScript .= ");\n";
            }
          }
          $sqlScript .= "\n";
        }

        if(empty($tables)) {
          // Database has no tables: write a header so the ZIP step always finds a dump file
          $sqlScript = '-- Backup of database "'. DB_NAME .'" created '. date('Y-m-d H:i:s') ."\n-- No tables found in this database\n";
        }

        // Save the SQL script to a backup file
        $fileHandler = fopen($file_name_db, 'w+');
        if($fileHandler === false) {
          throw new RuntimeException('Cannot open the dump file for writing: check the write permissions of the current directory');
        }
        $bytes_written = fwrite($fileHandler, $sqlScript);
        fclose($fileHandler);
        if($bytes_written === false) {
          throw new RuntimeException('Writing the dump file failed (out of disk space?)');
        }

        // Verify the dump file really exists and is not empty
        if(!file_exists($file_name_db) || filesize($file_name_db) === 0) {
          throw new RuntimeException('The dump file is missing or empty although it was written');
        }

        $bkp_db = true;
        if(empty($tables)) {
          $msg_state_db = 'Backup of database done (database "'. h(DB_NAME) .'" contains no tables, only a header was written)';
        }
        else {
          $msg_state_db = 'Backup of database done ('. number_format(filesize($file_name_db)) .' bytes)';
        }
      }
      catch (Throwable $e) {
        $bkp_db = false;
        $msg_state_db = 'Connection or query problem while dumping database "'. h(DB_NAME) .'": '. h($e->getMessage());
      }
    }
    else {
      $bkp_db = false;
      $msg_state_db = 'Missing configuration: '. implode(', ', $missing_db_config);
    }
  }

  return [$bkp_db, $msg_state_db];
}

/** Human readable byte count for the progress display */
function format_bytes(int $bytes): string {
  if($bytes >= 1073741824) {
    return number_format($bytes / 1073741824, 1) .' GB';
  }
  if($bytes >= 1048576) {
    return number_format($bytes / 1048576, 1) .' MB';
  }
  if($bytes >= 1024) {
    return number_format($bytes / 1024, 1) .' kB';
  }
  return $bytes .' bytes';
}

/**
 * Walk the directory tree once (metadata only, no file contents are read) and
 * collect what the slice-wise tar packs: regular files, symlinks (never
 * followed) and empty directories. Non-empty directories are left out on
 * purpose: tar creates them implicitly from the files below them, and listing
 * them would make tar recurse into them (archiving files again that a slice
 * has already packed).
 * The script's own directory is pruned so config.php never ends up in the list.
 * Returns [array entries, int bytes, bool has_newline_names].
 */
function scan_backup_tree(string $script_rel): array {
  $entries = [];
  $bytes = 0;
  $has_newline = false;
  $base = rtrim(SITE_BASE_DIR, '/');
  $walk = function (string $dir) use (&$walk, &$entries, &$bytes, &$has_newline, $script_rel, $base): void {
    foreach((array) @scandir($dir) as $name) {
      if($name === '.' || $name === '..') {
        continue;
      }
      $path = $dir .'/'. $name;
      if(is_link($path)) {
        // Symlinks are stored as links, the target is never packed twice
        $entries[] = $path;
        $has_newline = $has_newline || str_contains($name, "\n");
        continue;
      }
      if(is_dir($path)) {
        if($script_rel !== '' && substr($path, strlen($base) + 1) === $script_rel) {
          continue; // the script's own directory (config.php) is not part of the backup
        }
        $count_before = count($entries);
        $walk($path);
        if(count($entries) === $count_before) {
          $entries[] = $path; // nothing left inside: keep it as an empty directory
        }
        continue;
      }
      $entries[] = $path;
      $size = @filesize($path);
      $bytes += $size !== false ? (int) $size : 0;
      $has_newline = $has_newline || str_contains($name, "\n");
    }
  };
  $walk($base);
  return [$entries, $bytes, $has_newline];
}

/**
 * Test once per backup whether the host's tar can build the archive slice by
 * slice: create a small archive from a file list, append a second list and read
 * the members back. A host whose tar fails this cannot continue the chunked
 * backup; the caller then falls back to the classic single-run archive.
 */
function tar_append_supported(string $tar_bin): bool {
  $files = [];
  foreach(['_bkp_st_a', '_bkp_st_b', '_bkp_st_l1', '_bkp_st_l2', '_bkp_st_arc'] as $prefix) {
    // The self-test runs in the script's own directory: unlike a temp
    // directory it is guaranteed to be writable here (the backup files are
    // written there anyway). The files are removed before the backup scans
    // the tree, so they never end up in the archive.
    $tmp = @tempnam(__DIR__, $prefix);
    if($tmp === false) {
      // Cannot create test files: the chunked backup cannot run, use the safe path
      foreach($files as $file) {
        @unlink($file);
      }
      return false;
    }
    $files[] = $tmp;
  }
  [$file_a, $file_b, $list_a, $list_b, $archive] = $files;

  file_put_contents($file_a, "backup self-test a\n");
  file_put_contents($file_b, "backup self-test b\n");
  file_put_contents($list_a, $file_a ."\n");
  file_put_contents($list_b, $file_b ."\n");

  $exit_code = 0;
  $output = [];
  @exec(escapeshellarg($tar_bin) .' -c -f '. escapeshellarg($archive) .' -T '. escapeshellarg($list_a) .' 2>/dev/null', $output, $exit_code);
  if($exit_code === 0) {
    @exec(escapeshellarg($tar_bin) .' -r -f '. escapeshellarg($archive) .' -T '. escapeshellarg($list_b) .' 2>/dev/null', $output, $exit_code);
  }
  if($exit_code === 0) {
    $output = [];
    @exec(escapeshellarg($tar_bin) .' -t -f '. escapeshellarg($archive) .' 2>/dev/null', $output, $exit_code);
    $listing = implode("\n", $output);
    $exit_code = str_contains($listing, basename($file_a)) && str_contains($listing, basename($file_b)) ? 0 : 1;
  }

  foreach($files as $file) {
    @unlink($file);
  }
  return $exit_code === 0;
}

/**
 * Archive the whole tree in one tar run (the classic behaviour of this script).
 * Used when the host's tar cannot append (self-test failed), when file names
 * contain line breaks (tar -T cannot read them safely) or when there is
 * nothing to slice. Returns [bool success, string message, bool pending].
 */
function run_tar_oneshot(array $paths, string $tar_bin, bool $tar_gnu, string $script_rel): array {
  $file_name_data = $paths['tar'];
  $index_file = $paths['base'] .'_index.txt';
  $log_file = $paths['base'] .'_tar.log';

  // Remove leftovers from previous runs so the result check can't be fooled
  @unlink($file_name_data);
  @unlink($index_file);
  @unlink($log_file);

  // tar stores member names relative to the filesystem root (the leading
  // slash is removed), so the exclude pattern is built the same way
  $exclude_opt = '';
  if($script_rel !== '') {
    $member_root = ltrim(rtrim(SITE_BASE_DIR, '/'), '/');
    $exclude_pattern = ($member_root !== '' ? $member_root .'/': '') . $script_rel;
    // fnmatch metacharacters would make the pattern match unintended paths
    if(strpbrk($exclude_pattern, '*?[]\\') === false) {
      $exclude_opt = ' --exclude='. escapeshellarg($exclude_pattern);
    }
  }

  // Every argument is escaped: no value from the configuration can inject shell commands
  // --index-file (list of archived files) is only supported by GNU tar
  // --ignore-failed-read (GNU tar only) keeps the run going when a file is
  // deleted while the directory is walked (caches delete files continuously)
  $cmd_data = escapeshellarg($tar_bin)
    . $exclude_opt
    . ($tar_gnu ? ' --ignore-failed-read' : '')
    . ($tar_gnu ? ' --index-file='. escapeshellarg($index_file) .' -v' : '')
    .' -c -f '. escapeshellarg($file_name_data)
    .' '. escapeshellarg(rtrim(SITE_BASE_DIR, '/') .'/')
    .' 2> '. escapeshellarg($log_file);
  $output = [];
  $exit_code = -1;
  exec($cmd_data, $output, $exit_code);

  $log_data = file_exists($log_file) ? trim((string) file_get_contents($log_file)) : '';

  if($exit_code === 0) {
    $msg_state_data = 'Compressing files done';
    if(file_exists($index_file)) {
      $msg_state_data .= ' ('. count(file($index_file)) .' files archived)';
    }
    $result = [true, $msg_state_data, false];
  }
  elseif($exit_code === 1 && $tar_gnu) {
    // GNU tar exit code 1 = warnings only (e.g. "file changed as we read it"), archive is usable
    $result = [true, 'Archive created, but tar reported warnings:<pre>'. h($log_data) .'</pre>', false];
  }
  else {
    $result = [false, 'Error during compressing files, tar exited with code '. (int) $exit_code .'. Command:<br><pre>'. h($cmd_data) .'</pre>'. ($log_data !== '' ? '<pre>'. h($log_data) .'</pre>' : ''), false];
  }

  @unlink($index_file);
  @unlink($log_file);
  return $result;
}

/**
 * Create the TAR archive of the file backup in slices: every call packs as
 * many entries as fit into BKP_SLICE_BYTES or BKP_SLICE_SECONDS and then hands
 * over to the next request, so no single request runs into the host's time
 * limit. The progress (entry list, position, archive size) is kept in small
 * files next to the archive, which also makes an interrupted slice safe: a
 * request killed while tar was appending leaves garbage behind the last good
 * state, and the next call truncates it away before it continues.
 *
 * Hosts may also kill tar itself (SIGKILL, exit code 137) when a single run
 * runs too long: every tar run is then wrapped in the host's timeout program
 * (when one exists), and a killed slice is rolled back and retried with a
 * smaller budget derived from the measured write speed. After three kills in
 * a row the backup ends with an error instead of looping forever.
 *
 * Returns [bool success, string message, bool pending]; pending=true means
 * more slices follow and the caller should render the continue page.
 */
function create_file_backup(array $paths, string $tar_bin, bool $tar_gnu, string $script_rel, string $timeout_bin = ''): array {
  $tar_file = $paths['tar'];
  $list_file = $paths['base'] .'_files.txt';
  $state_file = $paths['base'] .'_chunk.txt';
  $slice_file = $paths['base'] .'_slice.txt';
  $log_file = $paths['base'] .'_tar.log';

  $state = is_file($state_file) ? json_decode((string) file_get_contents($state_file), true) : null;
  if(!is_array($state) || !isset($state['pos'], $state['total_files'], $state['total_bytes'], $state['tar_size'])) {
    $state = null;
  }

  if($state === null) {
    // First request of a backup: test once whether this tar can append, then
    // collect the list of entries to pack (see scan_backup_tree)
    if(!tar_append_supported($tar_bin)) {
      return run_tar_oneshot($paths, $tar_bin, $tar_gnu, $script_rel);
    }
    [$entries, $total_bytes, $has_newline] = scan_backup_tree($script_rel);
    if($entries === [] || $has_newline) {
      // Nothing to slice, or names tar -T cannot read: the classic single run
      // archives the tree correctly (e.g. an almost empty site)
      return run_tar_oneshot($paths, $tar_bin, $tar_gnu, $script_rel);
    }
    $state = [
      'pos'          => 0,
      'total_files'  => count($entries),
      'total_bytes'  => $total_bytes,
      'packed_files' => 0,
      'packed_bytes' => 0,
      'slices'       => 0,
      'warn_slices'  => 0,
      'tar_size'     => 0,
      'rate'         => 0.0,
      'kill_attempts'=> 0,
    ];
    if(file_put_contents($list_file, implode("\n", $entries) ."\n") === false) {
      return [false, 'The entry list of the backup could not be written. Check the write permissions of the script directory.', false];
    }
  }
  elseif(!is_file($list_file)) {
    return [false, 'The entry list of the running backup is missing. Please start the backup again with step 1.', false];
  }

  // Fields of state files written by older versions of this script
  $rate = isset($state['rate']) ? (float) $state['rate'] : 0.0;
  $kill_attempts = isset($state['kill_attempts']) ? (int) $state['kill_attempts'] : 0;

  // A slice the server killed three times in a row does not get a fourth
  // attempt (this covers resuming a backup that already failed here)
  if($kill_attempts >= 3) {
    return [false, 'Error during compressing files: the server interrupted this slice '. $kill_attempts .' times in a row. Please start the backup again with step 1, or contact your host about killed processes.', false];
  }

  // Roll back a slice that was interrupted (e.g. the host killed the request
  // while tar was appending): the archive is cut back to the last good state
  if(is_file($tar_file)) {
    clearstatcache();
    $current_size = (int) filesize($tar_file);
    if($current_size > (int) $state['tar_size']) {
      // ftruncate() needs a stream resource, not a path
      $handle = @fopen($tar_file, 'r+');
      $truncated = $handle !== false && @ftruncate($handle, (int) $state['tar_size']);
      if($handle !== false) {
        fclose($handle);
      }
      if(!$truncated) {
        return [false, 'The archive "'. h(basename($tar_file)) .'" could not be rolled back to its last good state (found '. $current_size .' bytes, expected '. (int) $state['tar_size'] .'). Please start the backup again with step 1.', false];
      }
    }
    elseif($current_size < (int) $state['tar_size']) {
      return [false, 'The archive "'. h(basename($tar_file)) .'" is smaller than expected (found '. $current_size .' bytes, expected '. (int) $state['tar_size'] .'). Please start the backup again with step 1.', false];
    }
  }
  elseif((int) $state['pos'] > 0) {
    // The archive vanished while the backup was running: appending to a
    // missing archive would silently start a new one and lose the earlier
    // slices, so the backup has to be restarted
    return [false, 'The archive "'. h(basename($tar_file)) .'" of the running backup is missing. Please start the backup again with step 1.', false];
  }

  // Take the next entries until a slice limit is reached; at least one entry
  // is always packed. Deleted entries are not skipped: tar reports them (its
  // exit code 1 is treated as a warning), everything else is packed.
  $pos = (int) $state['pos'];
  // Adaptive slice budget: once a slice has run, its measured write speed keeps
  // the next slice small enough for the host (a 100 MB slice can take minutes
  // on throttled shared hosting, which is what gets tar killed). The budget is
  // capped by the configured slice size and floored at BKP_MIN_SLICE_BYTES.
  $slice_budget = BKP_SLICE_BYTES;
  if($rate > 0) {
    $slice_budget = min(BKP_SLICE_BYTES, max(BKP_MIN_SLICE_BYTES, (int) round($rate * BKP_SLICE_SECONDS * 0.5)));
  }
  $handle = @fopen($list_file, 'rb');
  if($handle === false) {
    return [false, 'The entry list of the running backup cannot be read. Please start the backup again with step 1.', false];
  }
  $slice = [];
  $slice_bytes = 0;
  $slice_start = microtime(true);
  $skipped = 0;
  while(($line = fgets($handle)) !== false) {
    if(substr($line, -1) === "\n") {
      $line = substr($line, 0, -1);
    }
    if($skipped < $pos) {
      $skipped++;
      continue;
    }
    if($slice !== [] && ($slice_bytes >= $slice_budget || microtime(true) - $slice_start >= BKP_SLICE_SECONDS)) {
      break;
    }
    $slice[] = $line;
    // Symlinks cost nothing: tar stores the link, not the target
    $slice_bytes += is_link($line) ? 0 : (int) @filesize($line);
  }
  fclose($handle);
  if($slice === []) {
    return [false, 'The entry list of the running backup is inconsistent. Please start the backup again with step 1.', false];
  }

  // The first slice creates the archive, every later slice appends to it.
  // No --exclude is needed: scan_backup_tree() already left out the script's directory.
  // --ignore-failed-read (GNU tar only) turns entries that were deleted between
  // the scan and this slice into a warning instead of a fatal exit code 2:
  // caches such as boost-cache delete and rotate their files continuously, so
  // without the flag almost every slice would abort. Structural errors (the
  // archive or the list cannot be written/read) still exit with code 2, and
  // bsdtar already treats missing entries as warnings (exit code 1).
  $first_slice = $pos === 0;
  file_put_contents($slice_file, implode("\n", $slice) ."\n");
  @unlink($log_file);
  // Hard time cap per tar run: the slice budget bounds the amount of data,
  // but on a slow disk even a small slice can run for minutes, and hosts kill
  // long running processes (SIGKILL, exit code 137). The cap grows for the
  // last allowed attempt, to give a single large entry a fair chance.
  $timeout_cap = $kill_attempts < 2 ? (int) BKP_SLICE_SECONDS : (int) min(BKP_SLICE_SECONDS * 4, 120);
  $cmd_data = $timeout_bin !== '' ? escapeshellarg($timeout_bin) .' -s KILL '. $timeout_cap .' ' : '';
  $cmd_data .= escapeshellarg($tar_bin)
    . ($tar_gnu ? ' --ignore-failed-read' : '')
    . ($first_slice ? ' -c' : ' -r')
    . ' -f '. escapeshellarg($tar_file)
    .' -T '. escapeshellarg($slice_file)
    .' 2> '. escapeshellarg($log_file);
  $output = [];
  $exit_code = -1;
  $tar_started = microtime(true);
  exec($cmd_data, $output, $exit_code);
  $tar_seconds = microtime(true) - $tar_started;
  $log_data = file_exists($log_file) ? trim((string) file_get_contents($log_file)) : '';
  @unlink($slice_file);

  if($exit_code === 124 || $exit_code >= 128) {
    // The server (or our own timeout wrapper) killed tar: the archive holds a
    // partial member behind the last good state. Roll it back, remember how
    // fast tar managed to write, and retry the same slice with a smaller
    // budget. Exit code 2 (real tar errors) stays fatal below.
    clearstatcache();
    $written = is_file($tar_file) ? max(0, (int) filesize($tar_file) - (int) $state['tar_size']) : 0;
    $rate = $written > 0 ? $written / max(0.05, $tar_seconds) : 0.0;
    $rolled_back = true;
    if(is_file($tar_file) && (int) filesize($tar_file) > (int) $state['tar_size']) {
      // ftruncate() needs a stream resource, not a path
      $handle = @fopen($tar_file, 'r+');
      $rolled_back = $handle !== false && @ftruncate($handle, (int) $state['tar_size']);
      if($handle !== false) {
        fclose($handle);
      }
    }
    $kill_attempts++;
    $state['rate'] = round($rate, 1);
    $state['kill_attempts'] = $kill_attempts;
    $state_saved = file_put_contents($state_file, json_encode($state)) !== false;
    @unlink($log_file);
    if(!$rolled_back || !$state_saved) {
      return [false, 'Error during compressing files: the server interrupted the slice (exit code '. (int) $exit_code .') and the archive could not be rolled back to its last good state. Please start the backup again with step 1.', false];
    }
    if($kill_attempts >= 3) {
      // Name the largest entry of the slice: a single file that is too big for
      // the server's limits cannot be sliced, so the user needs to know which
      $largest = '';
      $largest_size = 0;
      foreach($slice as $entry) {
        $size = is_link($entry) ? 0 : (int) @filesize($entry);
        if($size > $largest_size) {
          $largest_size = $size;
          $largest = $entry;
        }
      }
      return [false, 'Error during compressing files: the server has interrupted this slice '. $kill_attempts .' times in a row (last exit code '. (int) $exit_code .' after '. round($tar_seconds, 1) .' s; the slice holds '. count($slice) .' file(s) with ~'. format_bytes($slice_bytes) .($largest !== '' ? ', the largest is '. h($largest) .' ('. format_bytes($largest_size) .')' : '') .'). Your server seems to kill long running processes - please contact your host, or try the backup again later.', false];
    }
    return [false, 'The server interrupted the slice after '. round($tar_seconds, 1) .' s (exit code '. (int) $exit_code .'). The archive was rolled back to its last good state; the next attempt packs a smaller portion.', true];
  }

  if($exit_code !== 0 && $exit_code !== 1) {
    return [false, 'Error during compressing files, tar exited with code '. (int) $exit_code .'. Command:<br><pre>'. h($cmd_data) .'</pre>'. ($log_data !== '' ? '<pre>'. h($log_data) .'</pre>' : ''), false];
  }

  $warning = false;
  if($exit_code === 1) {
    // Warnings only (e.g. a file was deleted between the scan and this slice,
    // or changed while it was read): everything that exists is in the archive
    $warning = true;
    $state['warn_slices'] = (int) $state['warn_slices'] + 1;
  }

  // A clean slice resets the kill ladder; its measured write speed sets the
  // budget of the next slice (see above)
  $state['rate'] = round($slice_bytes / max(0.05, $tar_seconds), 1);
  $state['kill_attempts'] = 0;

  // Record the progress, including the size of the archive: the next request
  // uses it to roll back a slice that was interrupted mid-write
  $state['pos'] = $pos + count($slice);
  $state['packed_files'] = (int) $state['packed_files'] + count($slice);
  $state['packed_bytes'] = (int) $state['packed_bytes'] + $slice_bytes;
  $state['slices'] = (int) $state['slices'] + 1;
  clearstatcache();
  $state['tar_size'] = is_file($tar_file) ? (int) filesize($tar_file) : 0;
  if(file_put_contents($state_file, json_encode($state)) === false) {
    return [false, 'The backup progress could not be saved. Please start the backup again with step 1.', false];
  }
  @unlink($log_file);

  if((int) $state['pos'] >= (int) $state['total_files']) {
    // Done: the entry list and the progress file are no longer needed
    @unlink($list_file);
    @unlink($state_file);
    $msg_state_data = 'Compressing files done ('. (int) $state['total_files'] .' files in '. (int) $state['slices'] .' slices)';
    if((int) $state['warn_slices'] > 0) {
      $msg_state_data .= ', tar reported warnings in '. (int) $state['warn_slices'] .' slice(s)';
    }
    return [true, $msg_state_data, false];
  }

  $msg_state_data = 'Packed '. (int) $state['slices'] .' slice(s): '. format_bytes((int) $state['packed_bytes']) .' of ~'. format_bytes((int) $state['total_bytes']) .' ('. (int) $state['packed_files'] .' of '. (int) $state['total_files'] .' files). Continuing with the next slice&hellip;';
  if((int) $state['warn_slices'] > 0) {
    $msg_state_data .= '<br>tar reported warnings in '. (int) $state['warn_slices'] .' slice(s) so far.';
  }
  if($warning) {
    $msg_state_data .= '<br>tar reported warnings in this slice:<pre>'. h($log_data) .'</pre>';
  }
  return [true, $msg_state_data, true];
}

/**
 * Form that continues the slice-wise file backup with the next request. On the
 * slice page it is submitted automatically when JavaScript is available (the
 * button is disabled while that happens, because the handover needs no user
 * action); on the intro page (resuming an unfinished backup) it is a plain
 * button. The POST carries the CSRF token like every other step.
 */
function tar_continue_form(bool $auto_submit): string {
  $form = '<form method="POST" action="index.php" id="bkp-continue-form" onsubmit="this.querySelector(\'button\').disabled = true">'
    . csrf_field()
    . '<input type="hidden" name="action" value="step">'
    . '<input type="hidden" name="step" value="1">'
    . '<input type="hidden" name="chunk_continue" value="1">'
    . '<button type="submit">'. spinner_icon() .'<span>Continue packing files</span></button>'
    . '</form>';
  if($auto_submit) {
    // Disable the button before handing over to the next request: the slice is
    // packed without any user action, and a click would start a competing
    // request while the server is still packing. form.submit() does not fire
    // the onsubmit handler that disables the button, and it submits the form
    // even with the button disabled (a programmatic submit needs no submitter)
    $form .= '<script>var f=document.getElementById(\'bkp-continue-form\');f.querySelector(\'button\').disabled = true;f.submit();</script>';
  }
  return $form;
}

/**
 * Create the ZIP archive of the save disk space mode: the files of SITE_BASE_DIR
 * are packed directly into the ZIP (no intermediate TAR), together with the
 * database dump when a database is configured. Symlinks are skipped, the
 * script's own directory is excluded (it contains config.php), empty directories
 * are preserved. Entry names mirror the TAR member names: full path from the
 * filesystem root without the leading slash, so both archive types restore the
 * same directory structure. Returns [bool success, string message].
 */
function create_directory_zip(array $paths): array {
  $file_name_zip = $paths['zip'];
  $file_name_sql = $paths['sql'];

  // Verify that the database dump exists before zipping, so the ZIP step can't
  // silently produce an archive without the database
  if(SITE_HAS_DB == true && (!file_exists($file_name_sql) || filesize($file_name_sql) === 0)) {
    return [false, 'Missing or empty source files: database dump (.sql). Please repeat the database backup step first.'];
  }

  @unlink($file_name_zip);
  $zip = new ZipArchive;
  if($zip->open($file_name_zip, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== TRUE) {
    return [false, 'Cannot create the ZIP file. ZipArchive status code: '. h($zip->getStatusString()) .' (check write permissions and available disk space)'];
  }

  try {
    // buildFromDirectory() has no way to exclude paths, so the directory is
    // walked manually (same filter as the PharData fallback of the TAR step)
    $script_rel = script_dir_relative();
    $iterator = new RecursiveCallbackFilterIterator(
      new RecursiveDirectoryIterator(rtrim(SITE_BASE_DIR, '/'), FilesystemIterator::SKIP_DOTS),
      function (SplFileInfo $file) use ($script_rel) {
        if($file->isLink()) {
          return false;
        }
        if($script_rel !== '' && $file->isDir()
          && rtrim($file->getPathname(), '/') === rtrim(SITE_BASE_DIR, '/') .'/'. $script_rel) {
          return false;
        }
        return true;
      }
    );
    $file_count = 0;
    foreach(new RecursiveIteratorIterator($iterator, RecursiveIteratorIterator::SELF_FIRST) as $file) {
      // Entry name as stored by tar: full path from the filesystem root, the
      // leading slash is removed
      $member = ltrim($file->getPathname(), '/');
      if($file->isDir()) {
        // Empty directories would vanish from the ZIP without an explicit entry
        $entries = @scandir($file->getPathname());
        if($entries !== false && count(array_diff($entries, ['.', '..'])) === 0) {
          $zip->addEmptyDir($member);
        }
      }
      else {
        $zip->addFile($file->getPathname(), $member);
        $file_count++;
      }
    }
    if(SITE_HAS_DB == true) {
      // The dump is stored like in the normal mode, named without the random token
      $zip->addFile($file_name_sql, preg_replace('/[^A-Za-z0-9_.-]/', '_', DB_NAME) .'.sql');
      $file_count++;
    }
    $zip->close();

    if(!file_exists($file_name_zip) || filesize($file_name_zip) === 0) {
      return [false, 'The ZIP file is empty although no error was reported.'];
    }
    return [true, 'Compressing files done ('. $file_count .' files, '. number_format(filesize($file_name_zip)) .' bytes)'];
  }
  catch (Throwable $e) {
    // Remove the partial archive: an open ZipArchive that was not closed cleanly
    // leaves an unusable file behind
    @unlink($file_name_zip);
    return [false, 'Error during compressing files: '. h($e->getMessage())];
  }
}

function spinner_icon(): string {
  return '<svg width="20" height="20" viewBox="0 0 20 20" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true"><path d="M17.5 9.16675C17.279 9.16675 17.067 9.25455 16.9108 9.41083C16.7545 9.56711 16.6667 9.77907 16.6667 10.0001C16.6766 11.5609 16.1419 13.0764 15.1547 14.2855C14.1675 15.4945 12.7896 16.3215 11.2583 16.6239C9.72702 16.9264 8.13817 16.6854 6.76544 15.9424C5.39271 15.1994 4.32203 14.0011 3.73779 12.5536C3.15356 11.1062 3.09235 9.50034 3.56471 8.01264C4.03706 6.52494 5.01342 5.24853 6.32561 4.40323C7.6378 3.55793 9.20369 3.19668 10.7536 3.38167C12.3035 3.56667 13.7403 4.28635 14.8167 5.41675H12.8167C12.5957 5.41675 12.3837 5.50455 12.2274 5.66083C12.0712 5.81711 11.9834 6.02907 11.9834 6.25008C11.9834 6.47109 12.0712 6.68306 12.2274 6.83934C12.3837 6.99562 12.5957 7.08341 12.8167 7.08341H16.5917C16.8127 7.08341 17.0247 6.99562 17.1809 6.83934C17.3372 6.68306 17.425 6.47109 17.425 6.25008V2.50008C17.425 2.27907 17.3372 2.06711 17.1809 1.91083C17.0247 1.75455 16.8127 1.66675 16.5917 1.66675C16.3707 1.66675 16.1587 1.75455 16.0024 1.91083C15.8462 2.06711 15.7584 2.27907 15.7584 2.50008V3.97508C14.3706 2.64846 12.5673 1.84171 10.6534 1.69119C8.73943 1.54067 6.83221 2.05562 5.25412 3.14899C3.67603 4.24236 2.52386 5.84709 1.99238 7.69191C1.4609 9.53673 1.5827 11.5085 2.3372 13.2739C3.09169 15.0392 4.43261 16.49 6.13327 17.3808C7.83393 18.2716 9.79002 18.5479 11.6709 18.163C13.5518 17.778 15.242 16.7555 16.456 15.2681C17.6699 13.7808 18.3331 11.9199 18.3334 10.0001C18.3334 9.77907 18.2456 9.56711 18.0893 9.41083C17.933 9.25455 17.721 9.16675 17.5 9.16675Z" fill="currentColor"/></svg>';
}

/** Button that starts a backup step as CSRF protected POST request */
function step_button(string $step, string $label): string {
  return '<form method="POST" action="index.php" onsubmit="this.querySelector(\'button\').disabled = true">'
    . csrf_field()
    . '<input type="hidden" name="action" value="step">'
    . '<input type="hidden" name="step" value="'. h($step) .'">'
    . '<button type="submit">'. spinner_icon() .'<span>'. h($label) .'</span></button>'
    . '</form>';
}

// ---------------------------------------------------------------------------
// Session and security headers
// ---------------------------------------------------------------------------

$https = !empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off';
$cookie_path = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/'))), '/') . '/';

ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
session_name('bkp_session');
session_set_cookie_params([
  'lifetime' => 0,
  'path'     => $cookie_path,
  'secure'   => $https,
  'httponly' => true,
  'samesite' => 'Strict',
]);
session_start();

header('X-Frame-Options: DENY');
header("Content-Security-Policy: frame-ancestors 'none'");
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store, max-age=0');

// ---------------------------------------------------------------------------
// Configuration and authentication
// ---------------------------------------------------------------------------

if(is_file(CONFIG_FILE)) {
  include CONFIG_FILE;
}
// Slice limits of the chunked TAR backup: every request packs entries until
// one of the limits is reached, then hands over to the next request, so no
// single request runs into the host's time limit. config.php may override
// them (e.g. for tests).
if(!defined('BKP_SLICE_BYTES')) {
  define('BKP_SLICE_BYTES', 104857600); // 100 MB of file data per request
}
if(!defined('BKP_SLICE_SECONDS')) {
  define('BKP_SLICE_SECONDS', 25); // or at most 25 seconds per request
}
// Floor of the adaptive slice budget: even after slow slices the next slice
// packs at least this many bytes of file data (or one entry, whichever fills
// a slice first), so progress is never reduced to a crawl
if(!defined('BKP_MIN_SLICE_BYTES')) {
  define('BKP_MIN_SLICE_BYTES', 2097152); // 2 MB
}
$config = defined('CONFIG') && CONFIG == true;
// Save disk space mode: optional, chosen during the setup. It skips the intermediate
// TAR archive and packs the files (plus the database dump) directly into the ZIP.
// Configurations of older versions do not define this constant: they keep the normal mode.
$save_disk_space_mode = defined('SAVE_DISK_SPACE_MODE') && SAVE_DISK_SPACE_MODE == true;
// Configurations of older versions have no password: they must be recreated
$config_outdated = $config && !defined('ADMIN_PASSWORD_HASH');
// Bind the login to the current password: a new setup invalidates existing sessions
$auth_fingerprint = defined('ADMIN_PASSWORD_HASH') ? hash('sha256', ADMIN_PASSWORD_HASH) : '';

$authenticated = $config && !$config_outdated
  && isset($_SESSION['auth']) && is_string($_SESSION['auth'])
  && hash_equals($auth_fingerprint, $_SESSION['auth']);

if($authenticated && (time() - (int) ($_SESSION['last_activity'] ?? 0)) > SESSION_IDLE_TIMEOUT) {
  unset($_SESSION['auth']);
  $authenticated = false;
}
if($authenticated) {
  $_SESSION['last_activity'] = time();
}

$action = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' ? post_value('action') : '';
$notice = '';
$login_error = '';

// Login
if($config && !$config_outdated && !$authenticated && $action === 'login') {
  if(!csrf_valid()) {
    $login_error = 'Your session has expired, please try again.';
  }
  elseif(password_verify(post_value('password', false), ADMIN_PASSWORD_HASH)) {
    session_regenerate_id(true);
    $_SESSION['auth'] = $auth_fingerprint;
    $_SESSION['last_activity'] = time();
    redirect_self();
  }
  else {
    // Slow down brute force attempts
    sleep(2);
    $login_error = 'Wrong password.';
  }
}

// Logout
if($authenticated && $action === 'logout' && csrf_valid()) {
  $_SESSION = [];
  session_destroy();
  redirect_self();
}

// ---------------------------------------------------------------------------
// Setup
// ---------------------------------------------------------------------------

$setup_errors = [];
$setup_done = false;
$setup_has_db = false;
$db_type = 'mysql';
$db_detect_msg = '';
$htaccess_ok = true;

if(!$config && $action === 'setup') {
  if(!csrf_valid()) {
    $setup_errors[] = 'Your session has expired, please submit the form again.';
  }

  $site_name = post_value('site-name');
  $admin_password = post_value('admin-password', false);
  $admin_password_confirm = post_value('admin-password-confirm', false);
  $setup_has_db = post_value('site-db') === 'true';
  $setup_save_disk_space = post_value('save-disk-space') === 'true';
  $site_db_name = post_value('site-db-name');
  $site_db_user = post_value('site-db-user');
  $site_db_psw = post_value('site-db-psw', false);
  $site_db_host = post_value('site-db-host');
  $site_base_dir = realpath((string) ($_SERVER['DOCUMENT_ROOT'] ?? ''));
  $site_url = (string) ($_SERVER['HTTP_HOST'] ?? '');
  // The Host header is sent by the client: only accept a plain host name with optional port
  if(!preg_match('/^[A-Za-z0-9.-]+(:\d{1,5})?$/', $site_url)) {
    $site_url = '';
  }

  if(!preg_match('/^[A-Za-z0-9_-]{1,40}$/', $site_name)) {
    $setup_errors[] = 'The site name may only contain letters, digits, "-" and "_" (max. 40 characters).';
  }
  if(strlen($admin_password) < MIN_PASSWORD_LENGTH) {
    $setup_errors[] = 'The password must have at least '. MIN_PASSWORD_LENGTH .' characters.';
  }
  elseif(!hash_equals($admin_password, $admin_password_confirm)) {
    $setup_errors[] = 'The passwords do not match.';
  }
  if($site_base_dir === false || !is_dir($site_base_dir)) {
    $setup_errors[] = 'The document root of the website could not be determined.';
  }
  if($setup_has_db) {
    foreach(['Database name' => $site_db_name, 'Database user' => $site_db_user, 'Database hostname' => $site_db_host] as $label => $value) {
      if($value === '' || has_control_chars($value) || $value[0] === '-') {
        $setup_errors[] = $label .' is missing or contains invalid characters.';
      }
    }
    if(has_control_chars($site_db_psw)) {
      $setup_errors[] = 'Database password contains invalid characters.';
    }
  }

  // Detect if the database server runs MariaDB or MySQL
  if(empty($setup_errors) && $setup_has_db) {
    $db_server = detect_db_server($site_db_host, $site_db_user, $site_db_psw, $site_db_name);
    if($db_server['type'] !== '') {
      $db_type = $db_server['type'];
      $db_detect_msg = '(version '. $db_server['version'] .')';
    }
    else {
      $db_detect_msg = '(could not be detected, MySQL assumed: '. $db_server['error'] .')';
    }
  }

  if(empty($setup_errors)) {
    $password_hash = password_hash($admin_password, PASSWORD_DEFAULT);
    $values = [
      // Shell access is detected on the server, never taken from the form.
      // Informational only: it is detected again before every backup.
      'SHELL'                => shell_status()[0],
      'SITE_NAME'            => $site_name,
      'SITE_HAS_DB'          => $setup_has_db,
      'SAVE_DISK_SPACE_MODE' => $setup_save_disk_space,
      'SITE_BASE_DIR'        => $site_base_dir,
      'SITE_URL'             => $site_url,
      'ADMIN_PASSWORD_HASH'  => $password_hash,
    ];
    if($setup_has_db) {
      $values += [
        'DB_NAME'     => $site_db_name,
        'DB_USER'     => $site_db_user,
        'DB_PASSWORD' => $site_db_psw,
        'DB_HOST'     => $site_db_host,
        'DB_TYPE'     => $db_type,
      ];
    }
    $values['CONFIG'] = true;

    // var_export() creates valid PHP literals: no user input can break out of the strings
    $data = "<?php\n// Generated by the backup script on ". date('Y-m-d H:i:s') .". Delete this file to run the setup again.\n";
    foreach($values as $name => $value) {
      $data .= 'define('. var_export($name, true) .', '. var_export($value, true) .");\n";
    }

    // Mode "x" fails if the file already exists (e.g. two setups submitted at the same time)
    $handle = @fopen(CONFIG_FILE, 'x');
    if($handle === false) {
      $setup_errors[] = 'Cannot create "config.php": it already exists or the directory is not writable.';
    }
    else {
      flock($handle, LOCK_EX);
      $bytes_written = fwrite($handle, $data);
      flock($handle, LOCK_UN);
      fclose($handle);
      if($bytes_written !== strlen($data)) {
        @unlink(CONFIG_FILE);
        $setup_errors[] = 'Writing "config.php" failed (out of disk space?).';
      }
      else {
        @chmod(CONFIG_FILE, 0600);
        $htaccess_ok = ensure_htaccess();
        // The person who ran the setup is logged in right away
        session_regenerate_id(true);
        $_SESSION['auth'] = hash('sha256', $password_hash);
        $_SESSION['last_activity'] = time();
        $setup_done = true;
      }
    }
  }
}

// ---------------------------------------------------------------------------
// Backup steps (only after login)
// ---------------------------------------------------------------------------

$state = '0';
$paths = null;

if($authenticated) {
  $htaccess_ok = ensure_htaccess();

  // Download the ZIP archive. On LiteSpeed the webserver sends the file itself
  // (X-LiteSpeed-Location internal redirect): PHP responses of several hundred
  // MB are rejected with HTTP 413 on such hosts. Everywhere else the file is
  // streamed in chunks, so it is never buffered in memory.
  if(isset($_GET['download'])) {
    $paths = backup_paths();
    if($paths !== null && is_file($paths['zip'])) {
      session_write_close();
      while(ob_get_level() > 0) {
        ob_end_clean();
      }
      $file_name = safe_download_name($paths['download']) . '.zip';
      $uri = is_litespeed() ? public_uri_for($paths['zip']) : null;
      header('Content-Type: application/zip');
      header('Content-Disposition: attachment; filename="'. $file_name .'"');
      if($uri !== null) {
        // The webserver reads the file from disk: no PHP response size limit applies
        header('X-LiteSpeed-Location: '. $uri);
        exit;
      }
      @set_time_limit(0);
      // With zlib.output_compression the response is compressed on the fly,
      // so its length is not known in advance
      if(!ini_get('zlib.output_compression')) {
        header('Content-Length: '. filesize($paths['zip']));
      }
      stream_file($paths['zip']);
      exit;
    }
    http_response_code(404);
    $notice = 'The backup file was not found. Please create a new backup.';
  }

  if($action === 'step') {
    $requested_step = post_value('step');
    // The valid step numbers depend on the mode: the normal mode has four steps,
    // the save disk space mode skips the TAR archive and therefore has fewer.
    // A step number that does not exist in the active mode re-renders the intro page
    $valid_steps = $save_disk_space_mode
      ? (SITE_HAS_DB == true ? ['1', '2', '3'] : ['1', '2'])
      : ['1', '2', '3', '4'];
    if(!csrf_valid()) {
      $notice = 'Your session has expired. Please start the backup again.';
    }
    elseif(in_array($requested_step, $valid_steps, true)) {
      // A continue request (chunk_continue) resumes the running file backup
      // with the next slice; any other step 1 starts a fresh backup
      $chunk_continue = $requested_step === '1' && post_value('chunk_continue') === '1';
      if($requested_step === '1' && !$chunk_continue) {
        // Remove the files of a previous, unfinished backup of this session
        $previous = backup_paths();
        if($previous !== null) {
          remove_backup_files([
            $previous['tar'],
            $previous['sql'],
            $previous['zip'],
            $previous['base'] .'_files.txt',
            $previous['base'] .'_chunk.txt',
            $previous['base'] .'_slice.txt',
            $previous['base'] .'_tar.log',
            $previous['base'] .'_index.txt',
          ]);
        }
        // A random token makes the file names impossible to guess
        $_SESSION['bkp_base'] = date('ymd') .'_bkp_'. SITE_NAME .'_'. bin2hex(random_bytes(16));
      }
      $paths = backup_paths();
      if($paths === null) {
        $notice = 'No backup in progress. Please start again with step 1.';
      }
      else {
        $state = $requested_step;
        // The last step deletes the backup files and forgets them: normal mode
        // step 4, save disk space mode step 3 (with database) or 2 (without)
        $cleanup_step = $save_disk_space_mode ? (SITE_HAS_DB == true ? '3' : '2') : '4';
        if($requested_step === $cleanup_step) {
          unset($_SESSION['bkp_base']);
        }
      }
    }
  }
}

// Detect shell access, programs and database server live before every backup:
// settings of the hosting (e.g. exec() enabled later) are taken into account without a new setup.
// Only the steps that need these programs trigger the detection: the normal mode uses tar for
// the file step and the dump for the database step, the save disk space mode never uses tar and
// needs the dump for its first step (plus the database status for the intro page)
$shell_status = [false, ''];
$tar_bin = '';
$tar_gnu = false;
$timeout_bin = '';
$dump_bin = '';
$db_server = null;
$detect_states = $save_disk_space_mode ? ['0', '1'] : ['0', '1', '2'];
if($authenticated && in_array($state, $detect_states, true)) {
  $shell_status = shell_status();
  if($shell_status[0] && !$save_disk_space_mode && $state !== '2') {
    $tar_bin = find_binary(['tar']);
    $tar_gnu = $tar_bin !== '' && is_gnu_tar($tar_bin);
    // coreutils timeout (or gtimeout on macOS) caps every tar run: hosts kill
    // long running processes before any PHP-side time limit could react
    $timeout_bin = $tar_bin !== '' ? find_binary(['timeout', 'gtimeout']) : '';
  }
  if(SITE_HAS_DB == true && ($save_disk_space_mode || $state !== '1')) {
    $db_server = detect_db_server(DB_HOST, DB_USER, DB_PASSWORD, DB_NAME);
    $db_type_live = $db_server['type'] !== '' ? $db_server['type'] : (defined('DB_TYPE') ? DB_TYPE : 'mysql');
    if($shell_status[0]) {
      // mysqldump is deprecated on MariaDB: prefer the program matching the server, fall back to the other one
      $dump_bin = find_binary($db_type_live === 'mariadb' ? ['mariadb-dump', 'mysqldump'] : ['mysqldump', 'mariadb-dump']);
    }
  }
}

// Make sure the CSRF token exists, then release the session lock for the long running steps
csrf_token();
session_write_close();
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="robots" content="noindex, nofollow">
  <title>Create a backup of "<?= h(defined('SITE_NAME') ? SITE_NAME : ''); ?>"</title>
  <style>
    body {
      background-color: #F1F1F1;
      font-family:'Courier New', Courier, monospace;
      color: #363636;
    }
    body > div {
      max-width: 400px;
      width: 100%;
      margin: 10vh auto;
      text-align: center;
    }
    i {
      font-size: 0.8rem;
    }
    a, button {
      display: flex;
      justify-content: center;
      align-content: center;
      gap: 12px;
      width: 100%;
      box-sizing: border-box;
      padding: 1rem;
      margin: 2rem 0;
      background-color: #5C0BB3;
      color: #F1F1F1;
      font-family: 'Courier New', Courier, monospace;
      font-size: 1rem;
      text-decoration: none;
      border: 2px solid #5C0BB3;
      cursor: pointer;
    }
    a:hover, button:hover {
      background-color: #D6C4FF;
      color: #5C0BB3;
    }
    a svg, button svg {
      visibility: hidden;
      margin-left: -30px;
    }
    a[disabled], button:disabled {
      background-color: grey;
      border-color: grey;
      color: #363636;
      opacity: 0.7;
      cursor: not-allowed;
    }
    a[disabled] svg, button:disabled svg {
      visibility: visible;
      animation: 3s linear 0s infinite normal spinning-button;
    }
    pre {
      padding: 0.2rem 0.4rem;
      background-color: lightgray;
      border-radius: 0.2rem;
      font-size: 12px;
      white-space: break-spaces;

    }
    @keyframes spinning-button {
      from {
        transform: rotate(0deg);
      }
      to {
        transform: rotate(360deg);
      }
    }
    form {
      text-align: left;
    }
    fieldset {
      display: none;
      padding: 0;
      border: none;
    }
    fieldset[data-show="is-toggled"] {
      display: block;
    }
    fieldset > div[data-show="is-toggled"] {
      display: none;
    }
    label {
      display: block;
      width: 100%;
      margin-bottom: 2rem;
    }
    input {
      font-size: 1rem;
    }
    input:not([type="checkbox"]) {
      width: 100%;
      padding: 0.5rem;
      box-sizing: border-box;
    }
    .error {
      color: #B00020;
    }
    .logout button {
      padding: 0.4rem;
      font-size: 0.8rem;
      background-color: transparent;
      color: #5C0BB3;
    }
  </style>
  <script>
    function toggleDbFields(el, required ='') {
      let dbFields = el.parentElement.nextElementSibling.querySelectorAll('input[type="text"]');
      if(dbFields && required > '') {
        dbFields.forEach((inputFields) => {
          inputFields.setAttribute('required', '');
        });
      }
      else if(dbFields && required == '') {
        dbFields.forEach((inputFields) => {
          inputFields.removeAttribute('required');
        });
      }
    }
    function toggleForm(id) {
      let elId = document.querySelector('#' + id);
      let toggleField = elId.parentElement.nextElementSibling;
      if(elId.checked) {
        toggleField.setAttribute('data-show', 'is-toggled');
        if(id == 'site-db') {
          toggleDbFields(elId, 'required')
        }
      }
      else {
        toggleField.setAttribute('data-show', '');
        if(id == 'site-db') {
          toggleDbFields(elId)
        }
      }
    }
  </script>
</head>
<body>
  <div>
    <?php if(!$htaccess_ok): ?>
      <p class="error">Warning: the file ".htaccess" could not be created. Backups and config.php may be accessible directly. Please check the write permissions.</p>
    <?php endif; ?>

    <?php if(!$config): ?>
      <h1>Configuration Backup Script</h1>
      <!-- Setup the configuration if doesn't already exists -->
      <?php if($setup_done): ?>
        <p>Setup configuration successfully</p>
        <?php if($setup_has_db): ?>
          <p>Database server detected: <?= $db_type == 'mariadb' ? 'MariaDB' : 'MySQL'; ?> <?= h($db_detect_msg); ?></p>
        <?php endif; ?>
        <a href="index.php">Start your first backup</a>

      <?php else: ?>
        <?php foreach($setup_errors as $setup_error): ?>
          <p class="error"><?= h($setup_error); ?></p>
        <?php endforeach; ?>
        <form action="index.php" method="POST">
          <?= csrf_field(); ?>
          <input type="hidden" name="action" value="setup">
          <label for="site-name">
            <p>Name of you site</p>
            <input type="text" name="site-name" id="site-name" pattern="[A-Za-z0-9_\-]{1,40}" maxlength="40" required value="<?= h(post_value('site-name')); ?>">
            <p><i>The name will be used for the backups file name. Enter a short name using only letters, digits, "-" and "_".</i></p>
          </label>
          <label for="admin-password">
            <p>Password for this backup script</p>
            <input type="password" name="admin-password" id="admin-password" minlength="<?= MIN_PASSWORD_LENGTH; ?>" autocomplete="new-password" required>
            <p><i>At least <?= MIN_PASSWORD_LENGTH; ?> characters. Needed every time you create a backup.</i></p>
          </label>
          <label for="admin-password-confirm">
            <p>Repeat password</p>
            <input type="password" name="admin-password-confirm" id="admin-password-confirm" minlength="<?= MIN_PASSWORD_LENGTH; ?>" autocomplete="new-password" required>
          </label>
          <label for="site-db">
            <input type="checkbox" name="site-db" id="site-db" value="true" onchange="toggleForm('site-db')">
            Do you use a database for your website?
          </label>
          <fieldset>
            <div class="db-fields">
              <label for="site-db-name">
                <p>Database name</p>
                <input type="text" name="site-db-name" id="site-db-name">
              </label>
              <label for="site-db-user">
                <p>Database user</p>
                <input type="text" name="site-db-user" id="site-db-user">
              </label>
              <label for="site-db-psw">
                <p>Database password</p>
                <input type="password" name="site-db-psw" id="site-db-psw" autocomplete="off">
              </label>
              <label for="site-db-host">
                <p>Database hostname</p>
                <input type="text" name="site-db-host" id="site-db-host" value="localhost">
                <p><i>Default value is <code>localhost</code></i></p>
              </label>
            </div>
          </fieldset>
          <label for="save-disk-space">
            <input type="checkbox" name="save-disk-space" id="save-disk-space" value="true">
            Save disk space mode
            <p><i>For webhosts with little disk space: the intermediate TAR file is skipped and the files (including the database dump) are packed directly into the ZIP. This setting cannot be changed later without deleting config.php and running the setup again.</i></p>
          </label>
          <button type="submit">
            <span>Save configuration</span>
          </button>
        </form>
      <?php endif; ?>

    <?php elseif($config_outdated): ?>
      <h1>Configuration outdated</h1>
      <p>The file "config.php" was created by an older version of this script without password protection.</p>
      <p>Please delete "config.php" on the server (e.g. via FTP/SSH) and reload this page to run the setup again.</p>

    <?php elseif(!$authenticated): ?>
      <h1>Backup Script Login</h1>
      <?php if($login_error !== ''): ?>
        <p class="error"><?= h($login_error); ?></p>
      <?php endif; ?>
      <form action="index.php" method="POST">
        <?= csrf_field(); ?>
        <input type="hidden" name="action" value="login">
        <label for="password">
          <p>Password</p>
          <input type="password" name="password" id="password" autocomplete="current-password" required autofocus>
        </label>
        <button type="submit"><span>Login</span></button>
      </form>

    <?php else: ?>
      <h1>Create a backup (step <?= h($state); ?>)</h1>
      <?php if($notice !== ''): ?>
        <p class="error"><?= h($notice); ?></p>
      <?php endif; ?>

      <?php if($save_disk_space_mode && $state === '0'): ?>
        <p>Create backup for website "<?= h(SITE_NAME); ?>".</p>
        <p>Save disk space mode is active: the intermediate TAR file is skipped and the files<?= SITE_HAS_DB == true ? ' and the database dump' : ''; ?> are packed directly into a ZIP archive.</p>
        <pre><?= h(SITE_BASE_DIR); ?></pre>
        <p><i>
          Shell commands: <?= $shell_status[0] ? 'available' : 'not available: '. h($shell_status[1]); ?><br>
          <?php if(SITE_HAS_DB == true && $db_server !== null): ?>
            Database server: <?= $db_server['type'] !== '' ? ($db_server['type'] === 'mariadb' ? 'MariaDB ' : 'MySQL ') . h($db_server['version']) : 'not detected: '. h($db_server['error']); ?><br>
            Database dump: <?= $dump_bin !== '' ? h($dump_bin) : 'PHP (mysqli)'; ?>
          <?php endif; ?>
        </i></p>
        <?= SITE_HAS_DB == true ? step_button('1', 'Backup database') : step_button('1', 'Create ZIP archive'); ?>

      <?php elseif($save_disk_space_mode && $state === '1'): ?>
        <?php if(SITE_HAS_DB == true): ?>
          <?php [$bkp_db, $msg_state_db] = create_database_dump($paths, $dump_bin); ?>
          <?php if($bkp_db == true): ?>
            <p>Created backup of database successfully🎉</p>
            <p><?= $msg_state_db; ?></p>
            <p>Compress data in a ZIP archive and prepare for download:</p>
            <?= step_button('2', 'Create ZIP archive'); ?>
          <?php else: ?>
            <p>Error during backup: <?= $msg_state_db; ?></p>
            <?= step_button('1', 'Try again'); ?>
          <?php endif; ?>
        <?php else: ?>
          <?php [$bkp_zip, $msg_state_zip] = create_directory_zip($paths); ?>
          <?php if($bkp_zip == true): ?>
            <p>Created ZIP archive successfully🎉</p>
            <p><?= $msg_state_zip; ?></p>
            <a href="index.php?download=1" target="_blank">Download ZIP [<?= number_format((filesize($paths['zip']) / pow(1024, 2)), 0, '.', "'"); ?> MB]</a>
            <p>Delete backup from server:</p>
            <?= step_button('2', 'Finish and cleanup'); ?>
          <?php else: ?>
            <p>Error during compressing files: <?= $msg_state_zip; ?></p>
            <?= step_button('1', 'Try again'); ?>
          <?php endif; ?>
        <?php endif; ?>

      <?php elseif($save_disk_space_mode && $state === '2' && SITE_HAS_DB == true): ?>
        <?php [$bkp_zip, $msg_state_zip] = create_directory_zip($paths); ?>
        <?php if($bkp_zip == true): ?>
          <p>Created ZIP archive successfully🎉</p>
          <p><?= $msg_state_zip; ?></p>
          <a href="index.php?download=1" target="_blank">Download ZIP [<?= number_format((filesize($paths['zip']) / pow(1024, 2)), 0, '.', "'"); ?> MB]</a>
          <p>Delete backup from server:</p>
          <?= step_button('3', 'Finish and cleanup'); ?>
        <?php else: ?>
          <p>Error during compressing files: <?= $msg_state_zip; ?></p>
          <?= step_button('2', 'Try again'); ?>
        <?php endif; ?>

      <?php elseif(($save_disk_space_mode && $state === '2' && SITE_HAS_DB != true) || ($save_disk_space_mode && $state === '3' && SITE_HAS_DB == true)): ?>
        <?php $cleanup_errors = cleanup_backup_files($paths); ?>
        <?= render_cleanup_result($cleanup_errors); ?>

      <?php elseif($state === '0'): ?>
        <p>Create backup for website "<?= h(SITE_NAME); ?>".</p>
        <p>Create backup of all files in directory using <?= $tar_bin !== '' ? '<code>tar</code> (shell)' : '<code>PharData</code> (PHP)'; ?>:</p>
        <pre><?= h(SITE_BASE_DIR); ?></pre>
        <p><i>
          Shell commands: <?= $shell_status[0] ? 'available' : 'not available: '. h($shell_status[1]); ?><br>
          <?php if($shell_status[0]): ?>
            tar: <?= $tar_bin !== '' ? h($tar_bin) . ($tar_gnu ? ' (GNU tar)' : '') : 'not found, PHP is used'; ?><br>
          <?php endif; ?>
          <?php if(SITE_HAS_DB == true && $db_server !== null): ?>
            Database server: <?= $db_server['type'] !== '' ? ($db_server['type'] === 'mariadb' ? 'MariaDB ' : 'MySQL ') . h($db_server['version']) : 'not detected: '. h($db_server['error']); ?><br>
            Database dump: <?= $dump_bin !== '' ? h($dump_bin) : 'PHP (mysqli)'; ?>
          <?php endif; ?>
        </i></p>
        <?php
        // An unfinished chunked file backup (started in an earlier request) can
        // be continued from the intro page, not just from the slice page
        $resume_paths = backup_paths();
        $chunk_resume = $resume_paths !== null && is_file($resume_paths['base'] .'_chunk.txt');
        ?>
        <?php if($chunk_resume): ?>
          <p>A file backup is in progress. Continue it:</p>
          <?= tar_continue_form(false); ?>
        <?php endif; ?>
        <?= step_button('1', 'Backup files'); ?>

      <?php elseif($state === '1'): ?>
        <?php
        $file_name_data = $paths['tar'];

        // The script's own directory must not end up in the archive: config.php
        // contains the database password in plain text
        $script_rel = script_dir_relative();

        if($tar_bin !== '') {
          // Slice-wise packing: every request packs as many entries as fit
          // into BKP_SLICE_BYTES / BKP_SLICE_SECONDS and then hands over to
          // the next request, so no single request runs into the host's time
          // limit. Falls back to a single run when the host's tar cannot
          // append (self-test) or when there is nothing to slice.
          [$bkp_data, $msg_state_data, $tar_pending] = create_file_backup($paths, $tar_bin, $tar_gnu, $script_rel, $timeout_bin);
        }
        else {
          $tar_pending = false;
          @unlink($file_name_data);
          try {
            // buildFromDirectory() has no way to exclude paths, so the directory
            // is walked manually: the script's own directory is skipped (it
            // contains config.php) and symlinks are never followed. Note: empty
            // directories are not stored by buildFromIterator().
            $phar = new PharData($file_name_data);
            $iterator = new RecursiveCallbackFilterIterator(
              new RecursiveDirectoryIterator(SITE_BASE_DIR, FilesystemIterator::SKIP_DOTS),
              function (SplFileInfo $file) use ($script_rel) {
                if($file->isLink()) {
                  return false;
                }
                if($script_rel !== '' && $file->isDir()
                  && rtrim($file->getPathname(), '/') === rtrim(SITE_BASE_DIR, '/') .'/'. $script_rel) {
                  return false;
                }
                return true;
              }
            );
            $phar->buildFromIterator(new RecursiveIteratorIterator($iterator), rtrim(SITE_BASE_DIR, '/'));

            $bkp_data = true;
            $msg_state_data = 'Compressing files done';
          }
          catch (Throwable $e) {
            $bkp_data = false;
            $msg_state_data = 'Error during compressing files: '. h($e->getMessage());
          }
        }
        // Verify the archive really exists and is not empty
        if($bkp_data && !$tar_pending && (!file_exists($file_name_data) || filesize($file_name_data) === 0)) {
          $bkp_data = false;
          $msg_state_data = 'The archive "'. h(basename($file_name_data)) .'" is missing or empty although no error was reported.';
        }
        ?>
        <?php if($tar_pending): ?>
          <p>File backup in progress&hellip;</p>
          <p><?= $msg_state_data; ?></p>
          <?= tar_continue_form(true); ?>
        <?php elseif($bkp_data == true): ?>
          <p>Created backup of all files successfully🎉</p>
          <p><?= $msg_state_data; ?></p>
          <?php echo SITE_HAS_DB == true ? '<p>Go on with backup of database:</p><pre>'. h(DB_NAME) .'</pre>' : '<p>Compress data in a ZIP archive and prepare for download:</p>'; ?>
          <?= SITE_HAS_DB == true ? step_button('2', 'Backup database') : step_button('3', 'Create ZIP archive'); ?>
        <?php else: ?>
          <p>Error during backup: <?= $msg_state_data; ?></p>
          <?= step_button('1', 'Try again'); ?>
        <?php endif; ?>

      <?php elseif($state === '2'): ?>
        <?php [$bkp_db, $msg_state_db] = create_database_dump($paths, $dump_bin); ?>
        <?php if($bkp_db == true): ?>
          <p>Created backup of database successfully🎉</p>
          <p><?= $msg_state_db; ?></p>
          <p>Compress data in a ZIP archive and prepare for download:</p>
          <?= step_button('3', 'Create ZIP archive'); ?>
        <?php else: ?>
          <p>Error during backup: <?= $msg_state_db; ?></p>
          <?= step_button('2', 'Try again'); ?>
        <?php endif; ?>

      <?php elseif($state === '3'): ?>
        <?php
        // create a ZIP archive with data and database
        $file_name_zip = $paths['zip'];
        $file_name_tar = $paths['tar'];
        $file_name_sql = $paths['sql'];
        $zip_sources_missing = [];

        // Verify that all source files exist and are not empty before zipping
        if(!file_exists($file_name_tar) || filesize($file_name_tar) === 0) {
          $zip_sources_missing[] = 'files archive (.tar)';
        }
        if(SITE_HAS_DB == true && (!file_exists($file_name_sql) || filesize($file_name_sql) === 0)) {
          $zip_sources_missing[] = 'database dump (.sql)';
        }

        if(!empty($zip_sources_missing)) {
          $bkp_zip = false;
          $msg_state_zip = 'Missing or empty source files: '. implode(', ', $zip_sources_missing) .'. Please repeat the corresponding backup step first.';
        }
        else {
          @unlink($file_name_zip);
          $zip = new ZipArchive;
          if($zip->open($file_name_zip, ZipArchive::CREATE | ZipArchive::OVERWRITE) === TRUE) {
            // Add files to the zip file, named without the random token
            $zip->addFile($file_name_tar, $paths['download'] .'.tar');
            if(SITE_HAS_DB == true) {
              $zip->addFile($file_name_sql, preg_replace('/[^A-Za-z0-9_.-]/', '_', DB_NAME) .'.sql');
            }

            // All files are added, so close the zip file.
            $zip->close();
            if(filesize($file_name_zip) > 0) {
              $bkp_zip = true;
              $msg_state_zip = 'Compressing files done ('. number_format(filesize($file_name_zip)) .' bytes)';
            }
            else {
              $bkp_zip = false;
              $msg_state_zip = 'The ZIP file is empty although no error was reported.';
            }
          }
          else {
            $bkp_zip = false;
            $msg_state_zip = 'Cannot create the ZIP file. ZipArchive status code: '. h($zip->getStatusString()) .' (check write permissions and available disk space)';
          }
        }
        ?>
        <?php if($bkp_zip == true): ?>
          <p>Created ZIP archive successfully🎉</p>
          <a href="index.php?download=1" target="_blank">Download ZIP [<?= number_format((filesize($file_name_zip) / pow(1024, 2)), 0, '.', "'"); ?> MB]</a>
          <p>Delete backup from server:</p>
          <?= step_button('4', 'Finish and cleanup'); ?>
        <?php else: ?>
          <p>Error during compressing files: <?= $msg_state_zip; ?></p>
          <?= step_button('3', 'Try again'); ?>
        <?php endif; ?>

      <?php elseif($state === '4'): ?>
        <?php $cleanup_errors = cleanup_backup_files($paths); ?>
        <?= render_cleanup_result($cleanup_errors); ?>

      <?php endif; ?>

      <form class="logout" action="index.php" method="POST">
        <?= csrf_field(); ?>
        <input type="hidden" name="action" value="logout">
        <button type="submit"><span>Logout</span></button>
      </form>
    <?php endif; ?>
  </div>
</body>
</html>
