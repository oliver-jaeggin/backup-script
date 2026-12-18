<?php
$state = isset($_GET['s']) ? $_GET['s'] : '0';
file_exists('config.php') ? include('config.php') : '';
$config = defined('CONFIG') ? CONFIG : false;
$file_name = defined('SITE_NAME') ? date('ymd') .'_bkp_'. SITE_NAME : '';
$url = defined('SITE_URL') && defined('SITE_DIR') ? 'http://'. SITE_URL . SITE_DIR .'/index.php' : '';
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta http-equiv="X-UA-Compatible" content="IE=edge">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Create a backup of "<?php echo defined('SITE_NAME') ? SITE_NAME : ''; ?>"</title>
</head>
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
</style>
<script>
  function toggleDbFields(el, required ='') {
    dbFields = el.parentElement.nextElementSibling.querySelectorAll('input[type="text"]');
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
<body>
  <div>
    <?php if($config == false): ?>
      <h1>Configuration Backup Script</h1>
      <!-- Setup the configuration if doesn't already exists -->
      <?php
      $shell = isset($_POST['shell']) ? $_POST['shell'] : false;
      $site_name = isset($_POST['site-name']) ? addslashes($_POST['site-name']) : '';
      $site_db = isset($_POST['site-db']) ? $_POST['site-db'] : '';
      $site_db_name = isset($_POST['site-db-name']) ? addslashes($_POST['site-db-name']) : '';
      $site_db_user = isset($_POST['site-db-user']) ? addslashes($_POST['site-db-user']) : '';
      $site_db_psw = isset($_POST['site-db-psw']) ? addslashes($_POST['site-db-psw']) : '';
      $site_db_host = isset($_POST['site-db-host']) ? addslashes($_POST['site-db-host']) : '';
      $site_base_dir = isset($_SERVER['DOCUMENT_ROOT']) ? $_SERVER['DOCUMENT_ROOT'] : '';
      $site_dir = isset($_SERVER['SCRIPT_NAME']) ? substr($_SERVER['SCRIPT_NAME'], 0, -10) : '';
      $site_url = isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : '';

      // Detect if the database server runs MariaDB or MySQL
      $db_type = 'mysql';
      $db_detect_msg = '';
      if($site_db == 'true' && $site_db_host && $site_db_user) {
        if(class_exists('mysqli')) {
          try {
            // Connect without selecting a database: only the server version is needed
            $detect_db = new mysqli($site_db_host, $site_db_user, $site_db_psw);
            if(!$detect_db->connect_error) {
              if(stripos($detect_db->server_info, 'mariadb') !== false) {
                $db_type = 'mariadb';
              }
            }
            else {
              $db_detect_msg = ' (database type could not be detected, MySQL assumed)';
            }
            $detect_db->close();
          }
          catch (Throwable $e) {
            $db_detect_msg = ' (database type could not be detected, MySQL assumed)';
          }
        }
        else {
          $db_detect_msg = ' (mysqli extension not available, MySQL assumed)';
        }
      }

      if($site_name > '' && $site_dir && $site_url):
        ?>
        <?php
        $file_config = $site_base_dir . $site_dir . '/config.php';
        $handle = fopen($file_config, 'a');
        $data =
          "<?php\n## Basic configuration\ndefine('SHELL', '". $shell ."');\ndefine('SITE_NAME', '". $site_name ."');\ndefine('SITE_HAS_DB', '". $site_db ."');\ndefine('SITE_BASE_DIR', '". $site_base_dir ."');\ndefine('SITE_DIR', '". $site_dir ."');\ndefine('SITE_URL', '". $site_url ."');\n##";
        fwrite($handle, $data);
        if($site_db == 'true') {
          $data = "\n## Configuration database\ndefine('DB_NAME', '". $site_db_name ."');\ndefine('DB_USER', '". $site_db_user ."');\ndefine('DB_PASSWORD', '". $site_db_psw ."');\ndefine('DB_HOST', '". $site_db_host ."');\ndefine('DB_TYPE', '". $db_type ."');\n##";
          fwrite($handle, $data);
        }
        $config = true;
        $data = "\ndefine('CONFIG', '". $config ."');";
        fwrite($handle, $data);
        fclose($handle);
        ?>
        <p>Setup configuration successfully</p>
        <?php if($site_db == 'true'): ?>
          <p>Database server detected: <?= $db_type == 'mariadb' ? 'MariaDB' : 'MySQL'; ?> <?= $db_detect_msg; ?></p>
        <?php endif; ?>
        <a href="<?php echo $url .'?s=0'; ?>" onclick="window.location.reload()">Start your first backup</a>

      <?php else: ?>
        <form action="index.php" method="POST">
          <?php
          ini_set('max_execution_time', '300');
          ini_set('set_time_limit', '0');
          $disabled_functions = array_map('trim', explode(',', (string) ini_get('disable_functions')));
          if(is_callable('shell_exec') && is_callable('exec')
            && !in_array('shell_exec', $disabled_functions, true)
            && !in_array('exec', $disabled_functions, true)) {
            $shell_access = true;
          }
          else {
            $shell_access = false;
          }
          ?>
          <input type="hidden" name="shell" id="shell" value="<?php echo $shell_access; ?>">
          <label for="site-name">
            <p>Name of you site</p>
            <input type="text" name="site-name" id="site-name" required>
            <p><i>The name will be used for the backups file name. Enter a short name using only alphabetic characters.</i></p>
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
                <input type="text" name="site-db-psw" id="site-db-psw">
              </label>
              <label for="site-db-host">
                <p>Database hostname</p>
                <input type="text" name="site-db-host" id="site-db-host" value="localhost">
                <p><i>Default value is <code>localhost</code></i></p>
              </label>
            </div>
          </fieldset>
          <button type="submit">
            <span>Save configuration</span>
          </button>
        </form>
      <?php endif; ?>

    <?php elseif($config == true): ?>
      <h1>Create a backup (step <?php echo $state; ?>)</h1>
      <?php if($state == '0'): ?>
        <p>Create backup for website "<?php echo SITE_NAME; ?>".</p>
        <p>Create backup of all files in directory using <?= SHELL == true ? '<code>tar</code> (SSH)' : '<code>PharData</code> (PHP)'; ?>:</p>
        <pre><?php echo SITE_BASE_DIR; ?></pre>
        <a href="<?php echo $url .'?s=1'; ?>" onclick="this.setAttribute('disabled', '')">
          <svg width="20" height="20" viewBox="0 0 20 20" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">
            <path d="M17.5 9.16675C17.279 9.16675 17.067 9.25455 16.9108 9.41083C16.7545 9.56711 16.6667 9.77907 16.6667 10.0001C16.6766 11.5609 16.1419 13.0764 15.1547 14.2855C14.1675 15.4945 12.7896 16.3215 11.2583 16.6239C9.72702 16.9264 8.13817 16.6854 6.76544 15.9424C5.39271 15.1994 4.32203 14.0011 3.73779 12.5536C3.15356 11.1062 3.09235 9.50034 3.56471 8.01264C4.03706 6.52494 5.01342 5.24853 6.32561 4.40323C7.6378 3.55793 9.20369 3.19668 10.7536 3.38167C12.3035 3.56667 13.7403 4.28635 14.8167 5.41675H12.8167C12.5957 5.41675 12.3837 5.50455 12.2274 5.66083C12.0712 5.81711 11.9834 6.02907 11.9834 6.25008C11.9834 6.47109 12.0712 6.68306 12.2274 6.83934C12.3837 6.99562 12.5957 7.08341 12.8167 7.08341H16.5917C16.8127 7.08341 17.0247 6.99562 17.1809 6.83934C17.3372 6.68306 17.425 6.47109 17.425 6.25008V2.50008C17.425 2.27907 17.3372 2.06711 17.1809 1.91083C17.0247 1.75455 16.8127 1.66675 16.5917 1.66675C16.3707 1.66675 16.1587 1.75455 16.0024 1.91083C15.8462 2.06711 15.7584 2.27907 15.7584 2.50008V3.97508C14.3706 2.64846 12.5673 1.84171 10.6534 1.69119C8.73943 1.54067 6.83221 2.05562 5.25412 3.14899C3.67603 4.24236 2.52386 5.84709 1.99238 7.69191C1.4609 9.53673 1.5827 11.5085 2.3372 13.2739C3.09169 15.0392 4.43261 16.49 6.13327 17.3808C7.83393 18.2716 9.79002 18.5479 11.6709 18.163C13.5518 17.778 15.242 16.7555 16.456 15.2681C17.6699 13.7808 18.3331 11.9199 18.3334 10.0001C18.3334 9.77907 18.2456 9.56711 18.0893 9.41083C17.933 9.25455 17.721 9.16675 17.5 9.16675Z" fill="currentColor"/>
          </svg>
          <span>Backup files</span>
        </a>

      <?php elseif($state == '1'): ?>
        <?php
        $file_name_data = $file_name .'.tar';
        if(SHELL == true) {
          if(!is_callable('exec')) {
            $bkp_data = false;
            $msg_state_data = 'The PHP function exec() is disabled on this server, but the configuration expects shell access.';
          }
          else {
            $index_file = 'index_tar.txt';
            $log_file = 'error_tar.log';

            // Remove leftovers from previous runs so the result check can't be fooled
            @unlink($file_name_data);
            @unlink($index_file);
            @unlink($log_file);

            $cmd_data = 'tar --index-file='. $index_file .' -v -c -f '. $file_name_data .' '. SITE_BASE_DIR .'/ 2> '. $log_file;
            exec($cmd_data, $output_data, $exit_code);

            $log_data = file_exists($log_file) ? trim(file_get_contents($log_file)) : '';

            if($exit_code === 0) {
              $bkp_data = true;
              $file_count = file_exists($index_file) ? count(file($index_file)) : 0;
              $msg_state_data = 'Compressing files done ('. $file_count .' files archived)';
            }
            elseif($exit_code === 1) {
              // tar exit code 1 = warnings only (e.g. "file changed as we read it"), archive is usable
              $bkp_data = true;
              $msg_state_data = 'Archive created, but tar reported warnings:<pre>'. htmlspecialchars($log_data) .'</pre>';
            }
            else {
              $bkp_data = false;
              $msg_state_data = 'Error during compressing files, tar exited with code '. $exit_code .'. Command:<br><pre>'. htmlspecialchars($cmd_data) .'</pre>'. ($log_data !== '' ? '<pre>'. htmlspecialchars($log_data) .'</pre>' : '');
            }

            @unlink($index_file);
            @unlink($log_file);
          }
        }
        elseif(SHELL != true) {
          @unlink($file_name_data);
          try {
            $phar = new PharData($file_name_data);
            $phar->buildFromDirectory(SITE_BASE_DIR .'/.');

            $bkp_data = true;
            $msg_state_data = 'Compressing files done';
          }
          catch (Throwable $e) {
            $bkp_data = false;
            $msg_state_data = 'Error during compressing files: '. htmlspecialchars($e->getMessage());
          }
        }
        // Verify the archive really exists and is not empty
        if($bkp_data && (!file_exists($file_name_data) || filesize($file_name_data) === 0)) {
          $bkp_data = false;
          $msg_state_data = 'The archive "'. $file_name_data .'" is missing or empty although no error was reported.';
        }
        ?>
        <?php if($bkp_data == true): ?>
          <p>Created backup of all files successfully🎉</p>
          <p><?php echo $msg_state_data; ?></p>
          <?php echo SITE_HAS_DB == true ? '<p>Go on with backup of database:</p><pre>'. DB_NAME .'</pre>' : '<p>Compress data in a ZIP archive and prepare for download:</p>'; ?>
          <a href="<?php echo SITE_HAS_DB == true ? $url .'?s=2' : $url .'?s=3'; ?>" onclick="this.setAttribute('disabled', '')">
            <svg width="20" height="20" viewBox="0 0 20 20" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">
              <path d="M17.5 9.16675C17.279 9.16675 17.067 9.25455 16.9108 9.41083C16.7545 9.56711 16.6667 9.77907 16.6667 10.0001C16.6766 11.5609 16.1419 13.0764 15.1547 14.2855C14.1675 15.4945 12.7896 16.3215 11.2583 16.6239C9.72702 16.9264 8.13817 16.6854 6.76544 15.9424C5.39271 15.1994 4.32203 14.0011 3.73779 12.5536C3.15356 11.1062 3.09235 9.50034 3.56471 8.01264C4.03706 6.52494 5.01342 5.24853 6.32561 4.40323C7.6378 3.55793 9.20369 3.19668 10.7536 3.38167C12.3035 3.56667 13.7403 4.28635 14.8167 5.41675H12.8167C12.5957 5.41675 12.3837 5.50455 12.2274 5.66083C12.0712 5.81711 11.9834 6.02907 11.9834 6.25008C11.9834 6.47109 12.0712 6.68306 12.2274 6.83934C12.3837 6.99562 12.5957 7.08341 12.8167 7.08341H16.5917C16.8127 7.08341 17.0247 6.99562 17.1809 6.83934C17.3372 6.68306 17.425 6.47109 17.425 6.25008V2.50008C17.425 2.27907 17.3372 2.06711 17.1809 1.91083C17.0247 1.75455 16.8127 1.66675 16.5917 1.66675C16.3707 1.66675 16.1587 1.75455 16.0024 1.91083C15.8462 2.06711 15.7584 2.27907 15.7584 2.50008V3.97508C14.3706 2.64846 12.5673 1.84171 10.6534 1.69119C8.73943 1.54067 6.83221 2.05562 5.25412 3.14899C3.67603 4.24236 2.52386 5.84709 1.99238 7.69191C1.4609 9.53673 1.5827 11.5085 2.3372 13.2739C3.09169 15.0392 4.43261 16.49 6.13327 17.3808C7.83393 18.2716 9.79002 18.5479 11.6709 18.163C13.5518 17.778 15.242 16.7555 16.456 15.2681C17.6699 13.7808 18.3331 11.9199 18.3334 10.0001C18.3334 9.77907 18.2456 9.56711 18.0893 9.41083C17.933 9.25455 17.721 9.16675 17.5 9.16675Z" fill="currentColor"/>
            </svg>
            <span><?php echo SITE_HAS_DB == true ? 'Backup database' : 'Create ZIP archive'; ?></span>
          </a>
        <?php elseif($bkp_data == false): ?>
          <p>Error during backup: <?php echo $msg_state_data; ?></p>
        <?php endif; ?>

      <?php elseif($state == '2'): ?>
        <?php
        if(SHELL == true) {
          if(!is_callable('exec')) {
            $bkp_db = false;
            $msg_state_db = 'The PHP function exec() is disabled on this server, but the configuration expects shell access.';
          }
          else {
            // Use mariadb-dump on MariaDB servers (mysqldump is deprecated/removed there)
            $dump_cmd = (defined('DB_TYPE') && DB_TYPE == 'mariadb') ? 'mariadb-dump' : 'mysqldump';
            $file_name_db = DB_NAME .'.sql';
            $log_file_db = 'error_mysqldump.log';
            $stderr_file_db = 'error_mysqldump_stderr.log';

            // Remove leftovers from previous runs so the result check can't be fooled
            @unlink($file_name_db);
            @unlink($log_file_db);
            @unlink($stderr_file_db);

            $cmd_db = $dump_cmd .' --log-error='. $log_file_db .' --no-tablespaces --host=' . DB_HOST . ' ' . DB_NAME .' > '. $file_name_db .' -u '. DB_USER .' -p\''. DB_PASSWORD .'\' 2> '. $stderr_file_db;
            exec($cmd_db, $output_db, $exit_code);

            $log_db = file_exists($log_file_db) ? trim(file_get_contents($log_file_db)) : '';
            // stderr captures shell-level problems, e.g. "command not found" when the dump binary is missing
            $stderr_db = file_exists($stderr_file_db) ? trim(file_get_contents($stderr_file_db)) : '';

            if($exit_code !== 0) {
              $bkp_db = false;
              $msg_state_db = 'The command "'. $dump_cmd .'" exited with code '. $exit_code .'.<pre>'. htmlspecialchars(trim($log_db ."\n". $stderr_db)) .'</pre>';
            }
            elseif(!file_exists($file_name_db) || filesize($file_name_db) === 0) {
              // e.g. the dump binary is not installed: no error log gets written, no dump file
              $bkp_db = false;
              $msg_state_db = 'The dump file "'. $file_name_db .'" is missing or empty. Check that "'. $dump_cmd .'" is installed and the database credentials are correct.<pre>'. htmlspecialchars(trim($log_db ."\n". $stderr_db)) .'</pre>';
            }
            else {
              $bkp_db = true;
              $msg_state_db = 'Backup of database done ('. number_format(filesize($file_name_db)) .' bytes)';
            }

            @unlink($log_file_db);
            @unlink($stderr_file_db);
          }
        }
        elseif(SHELL != true) {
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
              $fileHandler = fopen(DB_NAME .'.sql', 'w+');
              if($fileHandler === false) {
                throw new RuntimeException('Cannot open "'. DB_NAME .'.sql" for writing: check the write permissions of the current directory');
              }
              $bytes_written = fwrite($fileHandler, $sqlScript);
              fclose($fileHandler);
              if($bytes_written === false) {
                throw new RuntimeException('Writing "'. DB_NAME .'.sql" failed (out of disk space?)');
              }

              // Verify the dump file really exists and is not empty
              if(!file_exists(DB_NAME .'.sql') || filesize(DB_NAME .'.sql') === 0) {
                throw new RuntimeException('The dump file "'. DB_NAME .'.sql" is missing or empty although it was written');
              }

              $bkp_db = true;
              if(empty($tables)) {
                $msg_state_db = 'Backup of database done (database "'. DB_NAME .'" contains no tables, only a header was written)';
              }
              else {
                $msg_state_db = 'Backup of database done ('. number_format(filesize(DB_NAME .'.sql')) .' bytes)';
              }
            }
            catch (Throwable $e) {
              $bkp_db = false;
              $msg_state_db = 'Connection or query problem while dumping database "'. DB_NAME .'": '. htmlspecialchars($e->getMessage());
            }
          }
          else {
            $bkp_db = false;
            $msg_state_db = 'Missing configuration: '. implode(', ', $missing_db_config);
          }
        }
        ?>
        <?php if($bkp_db == true): ?>
          <p>Created backup of database successfully🎉</p>
          <p><?php echo $msg_state_db; ?></p>
          <p>Compress data in a ZIP archive and prepare for download:</p>
          <a href="<?php echo $url .'?s=3'; ?>" onclick="this.setAttribute('disabled', '')">
            <svg width="20" height="20" viewBox="0 0 20 20" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">
              <path d="M17.5 9.16675C17.279 9.16675 17.067 9.25455 16.9108 9.41083C16.7545 9.56711 16.6667 9.77907 16.6667 10.0001C16.6766 11.5609 16.1419 13.0764 15.1547 14.2855C14.1675 15.4945 12.7896 16.3215 11.2583 16.6239C9.72702 16.9264 8.13817 16.6854 6.76544 15.9424C5.39271 15.1994 4.32203 14.0011 3.73779 12.5536C3.15356 11.1062 3.09235 9.50034 3.56471 8.01264C4.03706 6.52494 5.01342 5.24853 6.32561 4.40323C7.6378 3.55793 9.20369 3.19668 10.7536 3.38167C12.3035 3.56667 13.7403 4.28635 14.8167 5.41675H12.8167C12.5957 5.41675 12.3837 5.50455 12.2274 5.66083C12.0712 5.81711 11.9834 6.02907 11.9834 6.25008C11.9834 6.47109 12.0712 6.68306 12.2274 6.83934C12.3837 6.99562 12.5957 7.08341 12.8167 7.08341H16.5917C16.8127 7.08341 17.0247 6.99562 17.1809 6.83934C17.3372 6.68306 17.425 6.47109 17.425 6.25008V2.50008C17.425 2.27907 17.3372 2.06711 17.1809 1.91083C17.0247 1.75455 16.8127 1.66675 16.5917 1.66675C16.3707 1.66675 16.1587 1.75455 16.0024 1.91083C15.8462 2.06711 15.7584 2.27907 15.7584 2.50008V3.97508C14.3706 2.64846 12.5673 1.84171 10.6534 1.69119C8.73943 1.54067 6.83221 2.05562 5.25412 3.14899C3.67603 4.24236 2.52386 5.84709 1.99238 7.69191C1.4609 9.53673 1.5827 11.5085 2.3372 13.2739C3.09169 15.0392 4.43261 16.49 6.13327 17.3808C7.83393 18.2716 9.79002 18.5479 11.6709 18.163C13.5518 17.778 15.242 16.7555 16.456 15.2681C17.6699 13.7808 18.3331 11.9199 18.3334 10.0001C18.3334 9.77907 18.2456 9.56711 18.0893 9.41083C17.933 9.25455 17.721 9.16675 17.5 9.16675Z" fill="currentColor"/>
            </svg>
            <span>Create ZIP archive</span>
          </a>
        <?php elseif($bkp_db == false): ?>
          <p>Error during backup: <?php echo $msg_state_db; ?></p>
        <?php endif; ?>

      <?php elseif($state == '3'): ?>
        <?php
        // create a ZIP archive with data and database
        $file_name_zip = $file_name .'.zip';
        $file_name_tar = $file_name .'.tar';
        $file_name_sql = defined('DB_NAME') ? DB_NAME .'.sql' : '';
        $zip_sources_missing = [];

        // Verify that all source files exist and are not empty before zipping
        if(!file_exists($file_name_tar) || filesize($file_name_tar) === 0) {
          $zip_sources_missing[] = $file_name_tar;
        }
        if(SITE_HAS_DB == true && (!file_exists($file_name_sql) || filesize($file_name_sql) === 0)) {
          $zip_sources_missing[] = $file_name_sql;
        }

        if(!empty($zip_sources_missing)) {
          $bkp_zip = false;
          $msg_state_zip = 'Missing or empty source files: '. implode(', ', $zip_sources_missing) .'. Please repeat the corresponding backup step first.';
        }
        else {
          @unlink($file_name_zip);
          $zip = new ZipArchive;
          if($zip->open($file_name_zip, ZipArchive::CREATE | ZipArchive::OVERWRITE) === TRUE) {
            // Add files to the zip file
            $zip->addFile($file_name_tar);
            if(SITE_HAS_DB == true) {
              $zip->addFile($file_name_sql);
            }

            // All files are added, so close the zip file.
            $zip->close();
            if(filesize($file_name_zip) > 0) {
              $bkp_zip = true;
              $msg_state_zip = 'Compressing files done ('. number_format(filesize($file_name_zip)) .' bytes)';
            }
            else {
              $bkp_zip = false;
              $msg_state_zip = 'The ZIP file "'. $file_name_zip .'" is empty although no error was reported.';
            }
          }
          else {
            $bkp_zip = false;
            $msg_state_zip = 'Cannot create "'. $file_name_zip .'". ZipArchive status code: '. $zip->getStatusString() .' (check write permissions and available disk space)';
          }
        }
        ?>
        <?php if($bkp_zip == true): ?>
          <p>Created ZIP archive successfully🎉</p>
          <a href="<?php echo $file_name .'.zip'; ?>" target="_blank">Download ZIP [<?php echo number_format((filesize($file_name .'.zip') / pow(1024, 2)), 0, '.', "'"); ?> MB]</a>
          <p>Delete backup from server:</p>
          <a href="<?php echo $url .'?s=4'; ?>" onclick="this.setAttribute('disabled', '')">
            <svg width="20" height="20" viewBox="0 0 20 20" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">
              <path d="M17.5 9.16675C17.279 9.16675 17.067 9.25455 16.9108 9.41083C16.7545 9.56711 16.6667 9.77907 16.6667 10.0001C16.6766 11.5609 16.1419 13.0764 15.1547 14.2855C14.1675 15.4945 12.7896 16.3215 11.2583 16.6239C9.72702 16.9264 8.13817 16.6854 6.76544 15.9424C5.39271 15.1994 4.32203 14.0011 3.73779 12.5536C3.15356 11.1062 3.09235 9.50034 3.56471 8.01264C4.03706 6.52494 5.01342 5.24853 6.32561 4.40323C7.6378 3.55793 9.20369 3.19668 10.7536 3.38167C12.3035 3.56667 13.7403 4.28635 14.8167 5.41675H12.8167C12.5957 5.41675 12.3837 5.50455 12.2274 5.66083C12.0712 5.81711 11.9834 6.02907 11.9834 6.25008C11.9834 6.47109 12.0712 6.68306 12.2274 6.83934C12.3837 6.99562 12.5957 7.08341 12.8167 7.08341H16.5917C16.8127 7.08341 17.0247 6.99562 17.1809 6.83934C17.3372 6.68306 17.425 6.47109 17.425 6.25008V2.50008C17.425 2.27907 17.3372 2.06711 17.1809 1.91083C17.0247 1.75455 16.8127 1.66675 16.5917 1.66675C16.3707 1.66675 16.1587 1.75455 16.0024 1.91083C15.8462 2.06711 15.7584 2.27907 15.7584 2.50008V3.97508C14.3706 2.64846 12.5673 1.84171 10.6534 1.69119C8.73943 1.54067 6.83221 2.05562 5.25412 3.14899C3.67603 4.24236 2.52386 5.84709 1.99238 7.69191C1.4609 9.53673 1.5827 11.5085 2.3372 13.2739C3.09169 15.0392 4.43261 16.49 6.13327 17.3808C7.83393 18.2716 9.79002 18.5479 11.6709 18.163C13.5518 17.778 15.242 16.7555 16.456 15.2681C17.6699 13.7808 18.3331 11.9199 18.3334 10.0001C18.3334 9.77907 18.2456 9.56711 18.0893 9.41083C17.933 9.25455 17.721 9.16675 17.5 9.16675Z" fill="currentColor"/>
            </svg>
            <span>Finish and cleanup</span>
          </a>
        <?php elseif($bkp_zip == false): ?>
          <p>Error during compressing files: <?php echo $msg_state_zip; ?></p>
        <?php endif; ?>

      <?php elseif($state == '4'): ?>
        <?php
        // cleanup created files
        $cleanup_files = [
          $file_name .'.zip',
          $file_name .'.tar'
        ];
        if(SITE_HAS_DB == true && defined('DB_NAME')) {
          $cleanup_files[] = DB_NAME .'.sql';
        }

        $cleanup_errors = [];
        foreach($cleanup_files as $cleanup_file) {
          if(file_exists($cleanup_file)) {
            if(!@unlink($cleanup_file)) {
              $last_error = error_get_last();
              $cleanup_errors[] = $cleanup_file .' ('. ($last_error ? $last_error['message'] : 'unknown error') .')';
            }
          }
        }

        // cleanup log files from all steps (old and new file names)
        $log_files = ['error_tar', 'index_tar.txt', 'error_tar.log', 'error_mysqldump', 'error_mysqldump.log', 'error_mysqldump_stderr.log'];
        foreach($log_files as $log_file) {
          if(file_exists($log_file)) {
            @unlink($log_file);
          }
        }

        if(empty($cleanup_errors)): ?>
          <?php if(SITE_HAS_DB == true): ?>
            <p>Files and database dump deleted from server</p>
          <?php else: ?>
            <p>Files deleted from server</p>
          <?php endif; ?>
          <a href="https://<?php echo SITE_URL; ?>/">Show website <?php echo SITE_URL; ?></a>
        <?php else: ?>
          <p>Error during deleting files, please check manually:<br><?php echo implode('<br>', array_map('htmlspecialchars', $cleanup_errors)); ?></p>
        <?php endif; ?>

      <?php endif; ?>
    <?php endif; ?>
  </div>
</body>
</html>
