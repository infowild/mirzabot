<?php
// Run against a local test MariaDB/MySQL instance with an account allowed to create a test schema.
$port = getenv('MIRZABOT_TEST_DB_PORT');
if ($port === false) {
    echo "SKIP: set MIRZABOT_TEST_DB_PORT for the local database integration test\n";
    exit;
}
ini_set('display_errors', 'stderr');
set_error_handler(function ($severity, $message, $file, $line) {
    throw new ErrorException($message, 0, $severity, $file, $line);
});

function expect($condition, string $label): void
{
    if (!$condition) {
        throw new RuntimeException($label);
    }
}

function testConnection($port, string $database = ''): PDO
{
    return new PDO(
        "mysql:host=127.0.0.1;port=$port;dbname=$database;charset=utf8mb4",
        getenv('MIRZABOT_TEST_DB_USER') ?: 'root',
        getenv('MIRZABOT_TEST_DB_PASSWORD') ?: '',
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
}

// Load the actual functions and panel class without production config or adapters.
foreach (['function.php', 'panels.php'] as $file) {
    $code = file_get_contents(__DIR__ . '/../' . $file);
    $code = preg_replace('/^(?:require_once |ini_set\()[^\r\n]*;\h*\r?$/m', '', $code);
    eval(substr($code, 5));
}

function sendmessage(...$parameters): array
{
    return ['ok' => true];
}

function jdate(string $format): string
{
    return date($format);
}

function runTogether(string $action, array $arguments): array
{
    global $dbname;
    $command = [PHP_BINARY];
    if (!php_ini_loaded_file()) {
        array_push($command, '-n', '-d', 'extension_dir=' . ini_get('extension_dir'), '-d', 'extension=pdo_mysql');
    }
    $workers = [];
    foreach ($arguments as $argument) {
        $process = proc_open(
            array_merge($command, [__FILE__, $dbname, $action, $argument]),
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        expect(is_resource($process), 'worker starts');
        $workers[] = [$process, $pipes];
    }
    $results = [];
    foreach ($workers as [$process, $pipes]) {
        $result = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        expect(proc_close($process) === 0 && $errors === '', "worker exits cleanly: $errors");
        $results[] = json_decode($result, true, 512, JSON_THROW_ON_ERROR);
    }
    return $results;
}

$textbotlang = require __DIR__ . '/../lang/fa.php';
$ManagePanel = new ManagePanel();
if (isset($argv[1])) {
    [$dbname, $action, $argument] = array_slice($argv, 1);
    expect(preg_match('/^mirzabot_test_[a-f0-9]{12}$/D', $dbname), 'isolated test schema');
    $pdo = testConnection($port, $dbname);
    $setting = select('setting', '*');
    $result = match ($action) {
        'stock' => $ManagePanel->createUser('test', 'plan', $argument, [
            'expire' => 0, 'data_limit' => 0, 'from_id' => 1, 'username' => 'fixture', 'type' => 'buy',
        ]),
        'payment' => DirectPayment($argument),
        'wallet' => reserveWalletFunds('1', 70),
        'commission' => incrementUserBalance('1', 5),
    };
    echo json_encode($result, JSON_THROW_ON_ERROR);
    exit;
}

$dbname = 'mirzabot_test_' . bin2hex(random_bytes(6));
$connection = testConnection($port);
$connection->exec("CREATE DATABASE `$dbname` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$workDirectory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . $dbname;
mkdir($workDirectory, 0700);
$originalDirectory = getcwd();
chdir($workDirectory);
try {
    $pdo = testConnection($port, $dbname);
    $pdo->exec("CREATE TABLE manualsell (id INT AUTO_INCREMENT PRIMARY KEY, codepanel VARCHAR(50), codeproduct VARCHAR(50), status VARCHAR(50), username VARCHAR(100), contentrecord TEXT)");
    $pdo->exec("CREATE TABLE marzban_panel (name_panel VARCHAR(50), code_panel VARCHAR(50), type VARCHAR(50),
        subvip VARCHAR(50), config VARCHAR(50), sublink VARCHAR(50), MethodUsername VARCHAR(50))");
    $pdo->exec("INSERT INTO marzban_panel VALUES ('test', 'test', 'Manualsale', 'offsubvip', 'offconfig', 'offsublink', 'random')");
    $pdo->exec("CREATE TABLE product (id INT AUTO_INCREMENT PRIMARY KEY, code_product VARCHAR(50), name_product VARCHAR(50), Location VARCHAR(50), agent VARCHAR(20))");
    $pdo->exec("INSERT INTO product (code_product, name_product, Location, agent) VALUES ('plan', 'fixture plan', 'test', 'f')");
    $pdo->exec("CREATE TABLE user (id VARCHAR(50) PRIMARY KEY, Balance VARCHAR(50), username VARCHAR(50),
        agent VARCHAR(20), Processing_value VARCHAR(50), affiliates VARCHAR(50), number VARCHAR(50))");
    $pdo->exec("INSERT INTO user VALUES ('1', '100', 'fixture_one', 'f', 'ongoing', '0', 'none'), ('2', '20', 'fixture_two', 'f', 'ongoing', '0', 'none')");
    $pdo->exec("CREATE TABLE invoice (id_invoice VARCHAR(50) PRIMARY KEY, id_user VARCHAR(50), username VARCHAR(50),
        Status VARCHAR(20), price_product INT, Service_time INT, Volume INT, name_product VARCHAR(50), Service_location VARCHAR(50), user_info TEXT, time_sell INT DEFAULT 0)");
    $pdo->exec("INSERT INTO invoice VALUES ('one', '1', 'same_name', 'unpaid', 80, 30, 2, 'fixture plan', 'test', NULL, DEFAULT),
        ('two', '2', 'same_name', 'unpaid', 80, 30, 2, 'fixture plan', 'test', NULL, DEFAULT)");
    $pdo->exec("CREATE TABLE Payment_report (id INT AUTO_INCREMENT PRIMARY KEY, id_user VARCHAR(50), id_order VARCHAR(50),
        price INT, payment_Status VARCHAR(50), Payment_Method VARCHAR(50), id_invoice VARCHAR(200))");
    $pdo->exec("INSERT INTO Payment_report (id_user, id_order, price, payment_Status, Payment_Method, id_invoice)
        VALUES ('1', 'deposit', 60, 'Unpaid', 'test', 'none'), ('2', 'failed-service', 70, 'Unpaid', 'test', 'getconfigafterpay|@two||plan')");
    $pdo->exec("CREATE TABLE setting (Channel_Report VARCHAR(50), keyboardmain TEXT, scorestatus INT, status_keyboard_config INT)");
    $pdo->exec("INSERT INTO setting VALUES ('', '{\"keyboard\":[]}', 0, 0)");
    $pdo->exec("CREATE TABLE affiliates (status_commission VARCHAR(50))");
    $pdo->exec("INSERT INTO affiliates VALUES ('offcommission')");
    $pdo->exec("CREATE TABLE admin (id_admin VARCHAR(50))");
    $pdo->exec("CREATE TABLE topicid (report VARCHAR(50), idreport INT)");
    $pdo->exec("INSERT INTO topicid VALUES ('buyreport', 0), ('otherservice', 0), ('otherreport', 0), ('errorreport', 0), ('porsantreport', 0)");

    $pdo->exec("INSERT INTO manualsell (codepanel, codeproduct, status, contentrecord) VALUES ('test', 'plan', 'active', 'fixture-config')");
    $pdo->exec("CREATE TRIGGER overlap_claim BEFORE UPDATE ON manualsell FOR EACH ROW DO SLEEP(0.4)");
    $results = runTogether('stock', ['buyer_one', 'buyer_two']);
    $successful = array_values(array_filter($results, fn($result) => $result['status'] === 'successful'));
    expect(count($successful) === 1, 'one stock item can be sold only once');
    expect($successful[0]['subscription_url'] === 'fixture-config', 'winner gets the stock item');
    expect($pdo->query("SELECT username FROM manualsell WHERE status = 'selled'")->fetchColumn() === $successful[0]['username'], 'stock assignment agrees with delivered account');
    $pdo->exec("INSERT INTO manualsell (codepanel, codeproduct, status, contentrecord) VALUES
        ('test', 'plan', 'active', 'fixture-a'), ('test', 'plan', 'active', 'fixture-b')");
    $results = runTogether('stock', ['buyer_three', 'buyer_four']);
    $links = array_column($results, 'subscription_url');
    sort($links);
    expect($links === ['fixture-a', 'fixture-b'], 'two buyers get distinct stock items');

    expect(paymentInvoice(['id_user' => '2'], '@two', true)['id_invoice'] === 'two', 'new checkout uses invoice ID');
    expect(paymentInvoice(['id_user' => '1'], '@two', true) === false, 'another user cannot own the reference');
    expect(paymentInvoice(['id_user' => '2'], 'same_name', true)['id_invoice'] === 'two', 'legacy lookup scopes username to the payer');
    $pdo->exec("INSERT INTO invoice SELECT 'three', '2', username, Status, price_product, Service_time, Volume, name_product, Service_location, NULL, 0 FROM invoice WHERE id_invoice = 'two'");
    expect(paymentInvoice(['id_user' => '2'], 'same_name', true) === false, 'ambiguous legacy reference is rejected');

    $results = runTogether('wallet', ['a', 'b']);
    expect(count(array_filter($results)) === 1, 'two simultaneous reservations cannot overdraw a prepaid wallet');
    expect((float) $pdo->query("SELECT Balance FROM user WHERE id = '1'")->fetchColumn() === 30.0, 'only one reservation is debited');
    runTogether('commission', ['a', 'b']);
    expect((float) $pdo->query("SELECT Balance FROM user WHERE id = '1'")->fetchColumn() === 40.0, 'both concurrent commissions are retained');

    $results = runTogether('payment', ['deposit', 'deposit']);
    expect(count(array_filter($results)) === 1, 'two workers settle the same payment once');
    expect((float) $pdo->query("SELECT Balance FROM user WHERE id = '1'")->fetchColumn() === 100.0, 'duplicate callback does not add wallet credit');
    expect($pdo->query("SELECT Processing_value FROM user WHERE id = '1'")->fetchColumn() === 'ongoing', 'settlement preserves an active conversation');

    $results = runTogether('payment', ['failed-service', 'failed-service']);
    expect(count(array_filter($results)) === 1, 'failed order payment is credited once');
    expect((float) $pdo->query("SELECT Balance FROM user WHERE id = '2'")->fetchColumn() === 90.0, 'out-of-stock order refunds both the wallet reservation and the confirmed payment');
    expect($pdo->query("SELECT Status FROM invoice WHERE id_invoice = 'two'")->fetchColumn() === 'unpaid', 'failed order does not become active');
    $pdo->exec("INSERT INTO invoice VALUES ('four', '1', 'first_account', 'unpaid', 80, 30, 2, 'fixture plan', 'test', NULL, DEFAULT),
        ('five', '2', 'second_account', 'unpaid', 80, 30, 2, 'fixture plan', 'test', NULL, DEFAULT)");
    $pdo->exec("INSERT INTO manualsell (codepanel, codeproduct, status, contentrecord) VALUES
        ('test', 'plan', 'active', 'fixture-c'), ('test', 'plan', 'active', 'fixture-d')");
    $pdo->exec("INSERT INTO Payment_report (id_user, id_order, price, payment_Status, Payment_Method, id_invoice) VALUES
        ('1', 'order-a', 50, 'Unpaid', 'test', 'getconfigafterpay|@four||plan'),
        ('2', 'order-b', 85, 'Unpaid', 'test', 'getconfigafterpay|@five||plan')");
    expect(runTogether('payment', ['order-a', 'order-b']) === [true, true], 'simultaneous purchases both settle');
    $services = $pdo->query("SELECT id_invoice, user_info FROM invoice WHERE Status = 'active' ORDER BY id_invoice")->fetchAll(PDO::FETCH_KEY_PAIR);
    expect(array_keys($services) === ['five', 'four'] && $services['five'] !== $services['four'], 'both invoices become active with distinct configurations');
    expect((float) $pdo->query("SELECT Balance FROM user WHERE id = '1'")->fetchColumn() === 70.0, 'purchase charges only the wallet share');
    expect((float) $pdo->query("SELECT Balance FROM user WHERE id = '2'")->fetchColumn() === 95.0, 'overpayment is credited to the correct wallet');
    expect($ManagePanel->DataUser('test', 'first_account')['subscription_url'] === $services['four'], 'service lookup returns the correct assigned configuration');
    expect($ManagePanel->DataUser('test', 'never_created')['status'] === 'Unsuccessful', 'missing manual service returns a controlled failure');
    echo "PASS: 21 MySQL/MariaDB order and wallet regression assertions\n";
} finally {
    $pdo = null;
    $connection->exec("DROP DATABASE `$dbname`");
    chdir($originalDirectory);
    $fixtureLog = $workDirectory . DIRECTORY_SEPARATOR . 'log.txt';
    if (is_file($fixtureLog)) {
        unlink($fixtureLog);
    }
    rmdir($workDirectory);
}
