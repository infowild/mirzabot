<?php
require_once __DIR__ . '/bootstrap.php';
ini_set('error_log', 'error_log');
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../botapi.php';
require_once __DIR__ . '/../panels.php';
require_once __DIR__ . '/../function.php';
require_once __DIR__ . '/../jdf.php';
require __DIR__ . '/../vendor/autoload.php';
$ManagePanel = new ManagePanel();
$setting = select("setting", "*");
$paymentreports = select("topicid","idreport","report","paymentreport","select")['idreport'];

function statusplisio($tx_id){
    global $connect;
$apinowpayments = mysqli_fetch_assoc(mysqli_query($connect, "SELECT (ValuePay) FROM PaySetting WHERE NamePay = 'apinowpayment'"))['ValuePay'];
$api_key = $apinowpayments;
$url = 'https://api.plisio.net/api/v1/operations?';
$url .= '&api_key=' . urlencode($api_key);
$url .= '&search=' . urlencode($tx_id);
$ch = curl_init($url);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_TIMEOUT, 10);
configureCurlTls($ch);
$response = curl_exec($ch);
curl_close($ch);
return is_string($response) ? json_decode($response, true) : null;

}
$list_service = mysqli_query($connect, "SELECT * FROM Payment_report WHERE payment_Status = 'Unpaid' AND Payment_Method = 'plisio'");
while ($row = mysqli_fetch_assoc($list_service)) {
    $Payment_report = mysqli_fetch_assoc(mysqli_query($connect, "SELECT * FROM Payment_report WHERE id_order = '{$row['id_order']}' LIMIT 1"));
    $textbotlang = languagechange();
    if ($Payment_report['payment_Status'] == "paid")continue;
    if (empty($Payment_report['dec_not_confirmed'])) continue;
    $StatusPayment = statusplisio($Payment_report['id_order']);
    $status = $StatusPayment['data']['operations'][0]['status'] ?? null;
    if ($status === 'cancelled') {
        $expire = $pdo->prepare("UPDATE Payment_report SET payment_Status = 'expire' WHERE id = ? AND payment_Status = 'Unpaid'");
        $expire->execute([$Payment_report['id']]);
        if ($expire->rowCount() === 1) {
            $textexpire = sprintf($textbotlang['hardcoded']['plisioTransactionExpired'], $Payment_report['id_order'], $Payment_report['price']);
            sendmessage($Payment_report['id_user'], $textexpire, null, 'html');
        }
    }
    if ($status === 'completed') {
        if (!DirectPayment($Payment_report['id_order'],"../images.jpg")) {
            continue;
        }
        $pricecashback = select("PaySetting", "ValuePay", "NamePay", "chashbackplisio","select")['ValuePay'];
    $Balance_id = mysqli_fetch_assoc(mysqli_query($connect, "SELECT * FROM user WHERE id = '{$Payment_report['id_user']}' LIMIT 1"));
    if($pricecashback != "0"){
        $result = ($Payment_report['price'] * $pricecashback) / 100;
        incrementUserBalance($Balance_id['id'], $result);
        $pricecashback =  number_format($pricecashback);
        $text_report = sprintf($textbotlang['hardcoded']['plisioGiftDepositNotice'], $result);
        sendmessage($Balance_id['id'], $text_report, null, 'HTML');
    }
    $text_reportpayment = sprintf($textbotlang['hardcoded']['plisioNewPaymentLog'], $Balance_id['username'], $Balance_id['id'], $Payment_report['price'], $StatusPayment['tx_url'][0], $StatusPayment['invoice_url'], $StatusPayment['invoice_total_sum']);
         if (strlen($setting['Channel_Report']) > 0) {
        telegram('sendmessage',[
        'chat_id' => $setting['Channel_Report'],
        'message_thread_id' => $paymentreports,
        'text' => $text_reportpayment,
        'parse_mode' => "HTML"
        ]);
    }
}
}
