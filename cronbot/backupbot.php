<?php
require_once __DIR__ . '/bootstrap.php';

const MIRZABOT_BACKUP_DIRECTORY = '/var/backups/mirzabot';
const MIRZABOT_BACKUP_PASSWORD_FILE = '/etc/mirzabot-backup/telegram-password';
const MIRZABOT_TELEGRAM_DOCUMENT_LIMIT = 50000000;

$mode = $argv[1] ?? '';
$backupOnly = $mode === '--local-only';
$sendExisting = $mode === '--send-existing';
if (!(($mode === '' && $argc === 1) || ($backupOnly && $argc === 2) ||
    ($sendExisting && $argc === 3 && preg_match('/\Abackup_\d{4}-\d{2}-\d{2}_\d{6}_[a-f0-9]{12}_telegram\.zip\z/', $argv[2])))) {
    fwrite(STDERR, "Usage: php8.2 backupbot.php [--local-only | --send-existing archive.zip]\n");
    exit(2);
}

umask(0077);
ini_set('display_errors', '0');
$discardErrors = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
ini_set('error_log', $discardErrors);
$projectDirectory = dirname(__DIR__);
chdir($projectDirectory);

$backupDirectory = MIRZABOT_BACKUP_DIRECTORY;
if (is_link($backupDirectory) || !is_dir($backupDirectory) || !is_writable($backupDirectory)
    || (fileperms($backupDirectory) & 0077) !== 0) {
    fwrite(STDERR, "backup=failed reason=private_directory_required\n");
    exit(1);
}

$lock = @fopen($backupDirectory . '/backup.lock', 'c');
if ($lock === false) {
    fwrite(STDERR, "backup=failed reason=lock_open_failed\n");
    exit(1);
}
if (!flock($lock, LOCK_EX | LOCK_NB, $wouldBlock)) {
    fwrite(STDERR, $wouldBlock ? "backup=running\n" : "backup=failed reason=lock_failed\n");
    exit($wouldBlock ? 75 : 1);
}

require_once $projectDirectory . '/config.php';
require_once $projectDirectory . '/function.php';
ini_set('error_log', $discardErrors);

function backupTelegramArchiveIsEncrypted(string $path): bool
{
    if (!is_file($path) || is_link($path)) {
        return false;
    }
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::CHECKCONS | ZipArchive::RDONLY) !== true) {
        return false;
    }
    $entry = $zip->statName('backup.sql');
    $valid = $zip->numFiles === 1 && ($entry['size'] ?? 0) > 0 &&
        ($entry['encryption_method'] ?? null) === ZipArchive::EM_AES_256;
    $zip->close();
    return $valid;
}

function backupCreateTelegramArchive(string $sql, string $temporary, string $final): bool
{
    $passwordFile = MIRZABOT_BACKUP_PASSWORD_FILE;
    if (!is_file($passwordFile) || is_link($passwordFile) || (fileperms($passwordFile) & 0037) !== 0) {
        return false;
    }
    $password = rtrim((string) file_get_contents($passwordFile), "\r\n");
    if (strlen($password) < 24) {
        return false;
    }

    $zip = new ZipArchive();
    if ($zip->open($temporary, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
        return false;
    }
    try {
        $encrypted = $zip->addFile($sql, 'backup.sql') &&
            $zip->setEncryptionName('backup.sql', ZipArchive::EM_AES_256, $password);
    } finally {
        $closed = $zip->close();
    }
    return $encrypted && $closed && backupTelegramArchiveIsEncrypted($temporary) &&
        chmod($temporary, 0600) && rename($temporary, $final);
}

function backupNotifyTelegram(?string $archive, bool $localOk): int
{
    require_once __DIR__ . '/../botapi.php';
    $setting = select('setting', '*');
    $channel = trim((string) ($setting['Channel_Report'] ?? ''));
    if ($channel === '' || $channel === '0') {
        fwrite(STDERR, "notification=failed reason=report_destination\n");
        return 2;
    }
    $topic = select('topicid', 'idreport', 'report', 'backupfile');
    $target = ['chat_id' => $channel, 'message_thread_id' => (int) ($topic['idreport'] ?? 0)];
    $size = $archive === null ? false : filesize($archive);

    if ($archive !== null && $size > 0 && $size <= MIRZABOT_TELEGRAM_DOCUMENT_LIMIT) {
        $result = telegram('sendDocument', $target + [
            'document' => new CURLFile($archive, 'application/zip', basename($archive)),
            'caption' => 'بکاپ رمزدار دیتابیس میرزابات. برای بازیابی، فایل ZIP و رمز آن را در بخش بکاپ و بازیابی پنل وارد کنید.',
        ], null, 120);
        if (!empty($result['ok'])) {
            echo "notification=ok document=sent\n";
            return 0;
        }
        fwrite(STDERR, 'notification=failed reason=document_upload api_code=' . (int) ($result['error_code'] ?? 0) . PHP_EOL);
        return 2;
    }

    $reason = $archive === null ? 'archive_unavailable' : 'document_size';
    $message = match (true) {
        !$localOk => '⚠️ تهیهٔ بکاپ میرزابات ناموفق بود.',
        $archive !== null => '⚠️ بکاپ ذخیره شد. حجم فایل برای ارسال از طریق ربات مناسب نیست.',
        default => '⚠️ بکاپ محلی ذخیره شد. ساخت نسخهٔ رمزدار تلگرام ناموفق بود.',
    };
    $result = telegram('sendmessage', $target + ['text' => $message]);
    fwrite(STDERR, 'notification=' . (!empty($result['ok']) ? 'ok' : 'failed') . " document=not_sent reason={$reason}\n");
    return 2;
}

if ($sendExisting) {
    $existingArchive = $backupDirectory . '/' . $argv[2];
    if (!class_exists(ZipArchive::class) || !backupTelegramArchiveIsEncrypted($existingArchive)) {
        fwrite(STDERR, "notification=failed reason=invalid_archive\n");
        exit(2);
    }
    try {
        exit(backupNotifyTelegram($existingArchive, true));
    } catch (Throwable $e) {
        fwrite(STDERR, "notification=failed reason=telegram\n");
        exit(2);
    }
}

$backupName = 'backup_' . gmdate('Y-m-d_His') . '_' . bin2hex(random_bytes(6));
$sqlFile = $backupDirectory . '/.' . $backupName . '.sql';
$temporaryZip = $backupDirectory . '/.' . $backupName . '.zip';
$finalZip = $backupDirectory . '/' . $backupName . '.zip';
$temporaryTelegramZip = $backupDirectory . '/.' . $backupName . '_telegram.zip';
$telegramZip = $backupDirectory . '/' . $backupName . '_telegram.zip';
$backupStage = 'dependencies';
$backupOk = false;
$telegramBackupOk = false;

try {
    if (!class_exists(ZipArchive::class) || !function_exists('exec')) {
        throw new RuntimeException();
    }

    $dumpBinary = null;
    foreach (['/usr/bin/mariadb-dump', '/usr/bin/mysqldump', '/usr/local/bin/mysqldump'] as $candidate) {
        if (is_executable($candidate)) {
            $dumpBinary = $candidate;
            break;
        }
    }
    if ($dumpBinary === null) {
        throw new RuntimeException();
    }

    $backupStage = 'database_dump';
    $dbhost = $dbhost ?? '';
    if ($dbhost === '' || $dbhost === '{database_url}') {
        $dbhost = 'localhost';
    }
    $command = sprintf(
        '%s --host=%s --user=%s --single-transaction --quick --no-tablespaces -- %s > %s 2>/dev/null',
        escapeshellarg($dumpBinary),
        escapeshellarg($dbhost),
        escapeshellarg($usernamedb),
        escapeshellarg($dbname),
        escapeshellarg($sqlFile)
    );
    $oldPassword = getenv('MYSQL_PWD');
    if (!putenv('MYSQL_PWD=' . $passworddb)) {
        throw new RuntimeException();
    }
    try {
        exec($command, $ignoredOutput, $dumpStatus);
    } finally {
        putenv($oldPassword === false ? 'MYSQL_PWD' : 'MYSQL_PWD=' . $oldPassword);
    }
    if ($dumpStatus !== 0 || !is_file($sqlFile) || filesize($sqlFile) <= 0) {
        throw new RuntimeException();
    }

    $backupStage = 'archive_creation';
    $archive = new ZipArchive();
    if ($archive->open($temporaryZip, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
        throw new RuntimeException();
    }
    try {
        if (!$archive->addFile($sqlFile, 'backup.sql') ||
            !$archive->addFile($projectDirectory . '/config.php', 'config.php')) {
            throw new RuntimeException();
        }

        foreach (select('botsaz', '*', null, null, 'fetchAll') as $bot) {
            $folder = $bot['id_user'] . $bot['username'];
            if (!preg_match('/\A[a-zA-Z0-9_]+\z/', $folder)) {
                throw new RuntimeException();
            }
            $entryBase = 'vpnbot/' . $folder;
            $botDirectory = $projectDirectory . '/' . $entryBase;
            if (is_link($botDirectory)) {
                throw new RuntimeException();
            }

            foreach (['product.json', 'product_name.json'] as $name) {
                $source = $botDirectory . '/' . $name;
                if (is_link($source) || (is_file($source) && !$archive->addFile($source, $entryBase . '/' . $name))) {
                    throw new RuntimeException();
                }
            }

            $dataDirectory = $botDirectory . '/data';
            if (is_link($dataDirectory)) {
                throw new RuntimeException();
            }
            if (!is_dir($dataDirectory)) {
                continue;
            }
            if (!$archive->addEmptyDir($entryBase . '/data')) {
                throw new RuntimeException();
            }
            $dataEntries = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($dataDirectory, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::SELF_FIRST
            );
            foreach ($dataEntries as $entry) {
                $relativePath = $dataEntries->getSubIterator()->getSubPathname();
                $entryName = $entryBase . '/data/' . str_replace(DIRECTORY_SEPARATOR, '/', $relativePath);
                if ($entry->isLink()) {
                    throw new RuntimeException();
                }
                if ($entry->isDir() ? !$archive->addEmptyDir($entryName) :
                    (!$entry->isFile() || !$archive->addFile($entry->getPathname(), $entryName))) {
                    throw new RuntimeException();
                }
            }
        }
    } finally {
        $archiveClosed = $archive->close();
    }
    if (!$archiveClosed) {
        throw new RuntimeException();
    }

    $backupStage = 'archive_validation';
    if ($archive->open($temporaryZip, ZipArchive::CHECKCONS | ZipArchive::RDONLY) !== true) {
        throw new RuntimeException();
    }
    $dumpEntry = $archive->statName('backup.sql');
    $configEntry = $archive->statName('config.php');
    $archive->close();
    if (($dumpEntry['size'] ?? 0) !== filesize($sqlFile) || ($configEntry['size'] ?? 0) === 0 ||
        !chmod($temporaryZip, 0600) || !rename($temporaryZip, $finalZip)) {
        throw new RuntimeException();
    }
    $backupOk = true;
    echo "backup=ok\n";
    $backupStage = 'telegram_archive';
    $telegramBackupOk = backupCreateTelegramArchive($sqlFile, $temporaryTelegramZip, $telegramZip);
    if (!$telegramBackupOk) {
        throw new RuntimeException();
    }
    printf("telegram_archive=%s bytes=%d\n", basename($telegramZip), filesize($telegramZip));
} catch (Throwable $e) {
    $failedOutput = $backupOk ? 'telegram_archive' : 'backup';
    fwrite(STDERR, "{$failedOutput}=failed reason={$backupStage}\n");
} finally {
    foreach ([$sqlFile, $temporaryZip, $temporaryTelegramZip] as $partialFile) {
        if (is_file($partialFile)) {
            unlink($partialFile);
        }
    }
}

if (!$backupOnly) {
    try {
        $notifyStatus = backupNotifyTelegram($telegramBackupOk ? $telegramZip : null, $backupOk);
        exit($backupOk ? $notifyStatus : 1);
    } catch (Throwable $e) {
        fwrite(STDERR, "notification=failed\n");
        exit($backupOk ? 2 : 1);
    }
}

exit($backupOk ? ($telegramBackupOk ? 0 : 2) : 1);
