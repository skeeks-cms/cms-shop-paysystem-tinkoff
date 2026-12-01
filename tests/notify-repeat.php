<?php
/**
 * Уведомление Т-Банка CONFIRMED: повтор не создаёт второй платёж, счёт без заказа
 * оплачивается без ошибки, счёт заказа отмечает и заказ. Плюс защита оплаты
 * заказа с частично оплаченным счётом (cms-shop OrderController). На локальной
 * базе, всё в транзакции с откатом; к банку запросов нет.
 *
 * TINKOFF_NOTIFY_TEST=local php tests/notify-repeat.php
 */
if (getenv('TINKOFF_NOTIFY_TEST') !== 'local') {
    throw new RuntimeException('Set TINKOFF_NOTIFY_TEST=local.');
}
define('ROOT_DIR', getenv('TEST_APP_ROOT') ?: '/app');
define('YII_ENV', 'dev');
define('YII_DEBUG', true);
require ROOT_DIR.'/vendor/skeeks/cms/bootstrap.php';
$config = new Yiisoft\Config\Config(new Yiisoft\Config\ConfigPaths(ROOT_DIR, 'config'), null, [Yiisoft\Config\Modifier\RecursiveMerge::groups('web', 'web-'.ENV, 'params', 'params-web-'.ENV)], 'params-web-'.ENV);
$c = $config->get($config->has('web-'.ENV) ? 'web-'.ENV : 'web');
$c['components']['request']['scriptFile'] = ROOT_DIR.'/frontend/web/index.php';
$c['components']['request']['scriptUrl'] = '/index.php';
$c['components']['user']['enableSession'] = false;
new yii\web\Application($c);
Yii::$app->errorHandler->unregister();

use skeeks\cms\shop\controllers\OrderController;
use skeeks\cms\shop\models\ShopBill;
use skeeks\cms\shop\models\ShopOrder;
use skeeks\cms\shop\models\ShopPayment;
use skeeks\cms\shop\tinkoff\controllers\TinkoffController;

$checks = 0;
function check($ok, $message)
{
    global $checks;
    if (!$ok) {
        throw new RuntimeException('FAIL: '.$message);
    }
    ++$checks;
    echo "ok   {$message}\n";
}

$db = Yii::$app->db;
$tx = $db->beginTransaction();
try {
    $paySystemId = (int)($db->createCommand("SELECT id FROM shop_pay_system WHERE component LIKE '%tinkoff%' LIMIT 1")->queryScalar() ?: 9);
    $bill = function (array $attrs = []) use ($db, $paySystemId) {
        $db->createCommand()->insert('shop_bill', array_merge(['created_at' => time(), 'shop_pay_system_id' => $paySystemId, 'amount' => 100,
            'currency_code' => 'RUB', 'code' => 'tnk-'.uniqid('', true), 'description' => 'tinkoff notify test', 'cms_user_id' => (int)$db->createCommand('SELECT id FROM cms_user ORDER BY id LIMIT 1')->queryScalar()], $attrs))->execute();
        return ShopBill::findOne((int)$db->getLastInsertID());
    };
    // Тестовый терминал в транзакции: настоящие ключи стенда не используются.
    $db->createCommand()->update('shop_pay_system', ['component_config' => serialize([
        'terminal_key' => 'TestTerminal', 'terminal_password' => 'test-password', 'is_receipt' => '0', 'tinkoff_url' => 'https://securepay.tinkoff.ru/v2/',
    ])], ['id' => $paySystemId])->execute();
    $sign = function (array $data, $password = 'test-password') {
        $copy = [];
        foreach ($data as $k => $v) {
            $copy[$k] = is_bool($v) ? ($v ? 'true' : 'false') : (string)$v;
        }
        $copy['Password'] = $password;
        ksort($copy);
        $data['Token'] = hash('sha256', implode($copy));
        return $data;
    };
    $notify = function (ShopBill $bill, $paymentId, $password = 'test-password', $terminal = 'TestTerminal') use ($sign) {
        $data = $sign(['TerminalKey' => $terminal, 'OrderId' => (string)$bill->id, 'Success' => true, 'Status' => 'CONFIRMED', 'PaymentId' => $paymentId, 'Amount' => 10000], $password);
        Yii::$app->request->setRawBody(json_encode($data));
        $controller = new TinkoffController('tinkoff', Yii::$app);
        return $controller->actionNotify();
    };

    echo "--- подлинность уведомления\n";
    $f = $bill();
    $r = $notify($f, 'test-fake-'.$f->id, 'wrong-password');
    $f->refresh();
    check($r !== 'OK' && strpos((string)$r, 'подпись Token не совпала') !== false && !$f->paid_at && !ShopPayment::find()->andWhere(['external_id' => 'test-fake-'.$f->id])->exists(), 'поддельная подпись — счёт и платежи не меняются, причина понятна');
    $r = $notify($f, 'test-fake2-'.$f->id, 'test-password', 'OtherTerminal');
    $f->refresh();
    check($r !== 'OK' && strpos((string)$r, 'ключ терминала') !== false && !$f->paid_at, 'чужой терминал — отказ с понятной причиной');

    echo "--- счёт без заказа, повтор уведомления\n";
    $b = $bill();
    $r1 = $notify($b, 'test-pay-'.$b->id);
    $r2 = $notify($b, 'test-pay-'.$b->id);
    $b->refresh();
    $count = (int)ShopPayment::find()->andWhere(['external_id' => 'test-pay-'.$b->id])->count();
    check($r1 === 'OK' && $r2 === 'OK', 'оба уведомления ответили OK (банк перестанет повторять)');
    check($b->paid_at && $b->shop_payment_id && $count === 1, 'счёт без заказа оплачен, платёж ровно один');
    check(ShopPayment::findOne($b->shop_payment_id)->external_id === 'test-pay-'.$b->id, 'у платежа сохранён идентификатор платежа банка');
    $r3 = $notify($b, 'test-pay2-'.$b->id);
    $b->refresh();
    $second = ShopPayment::find()->andWhere(['external_id' => 'test-pay2-'.$b->id])->one();
    check($r3 === 'OK' && $second && (int)$b->shop_payment_id !== (int)$second->id
        && !\skeeks\cms\shop\models\ShopBill2payment::find()->andWhere(['shop_payment_id' => $second->id])->exists(), 'второй реальный платёж по оплаченному счёту записан отдельно, без привязки (переплата для разбора)');
    $bp = (int)\skeeks\cms\shop\models\ShopPaymentAllocationOp::find()->andWhere(['action' => 'bill-paid', 'shop_bill_id' => $b->id])->count();
    check($bp === 1, 'переход «счёт оплачен» от шлюза записан ровно один раз');

    echo "--- повтор уведомления по платежу прежней версии (PaymentId только в external_data)\n";
    $lb = $bill();
    $lp = new ShopPayment();
    $lp->setAttributes(['is_debit' => 1, 'amount' => 100, 'currency_code' => 'RUB', 'shop_pay_system_id' => $paySystemId, 'comment' => 'old acquiring'], false);
    $lp->cms_site_id = Yii::$app->skeeks->site->id;
    $lp->external_data = ['PaymentId' => 'legacy-'.$lb->id, 'Status' => 'CONFIRMED'];
    $lp->save(false);
    $db->createCommand()->update('shop_bill', ['paid_at' => time(), 'shop_payment_id' => $lp->id], ['id' => $lb->id])->execute();
    $before = (int)ShopPayment::find()->count();
    $r = $notify(ShopBill::findOne($lb->id), 'legacy-'.$lb->id);
    check($r === 'OK' && (int)ShopPayment::find()->count() === $before && ShopPayment::findOne($lp->id)->external_id === 'legacy-'.$lb->id, 'повтор узнан: нового платежа нет, external_id дописан');

    echo "--- подтверждение банка после частичной оплаты другим способом\n";
    $pb = $bill();
    $manual = new ShopPayment();
    $manual->setAttributes(['is_debit' => 1, 'amount' => 40, 'currency_code' => 'RUB', 'comment' => 'manual 40', 'cms_user_id' => $pb->cms_user_id], false);
    $manual->cms_site_id = Yii::$app->skeeks->site->id;
    $manual->bills = [$pb->id];
    $manual->save(false);
    $r = $notify(ShopBill::findOne($pb->id), 'late-'.$pb->id);
    $pb = ShopBill::findOne($pb->id);
    $bank = ShopPayment::find()->andWhere(['external_id' => 'late-'.$pb->id])->one();
    $link = \skeeks\cms\shop\models\ShopBill2payment::find()->select('amount')->andWhere(['shop_bill_id' => $pb->id, 'shop_payment_id' => $bank->id])->scalar();
    check($r === 'OK' && $pb->paid_at && $pb->paidTotal === 100.0 && round((float)$link, 2) === 60.0 && $bank->freeAmount === 40.0,
        'счёт оплачен ровно на 100: 40 + 60 из банка, 40 банка — аванс клиента');

    echo "--- счёт заказа\n";
    $orderId = (int)$db->createCommand('SELECT id FROM shop_order ORDER BY id DESC LIMIT 1')->queryScalar();
    if ($orderId) {
        $db->createCommand()->update('shop_order', ['paid_at' => null], ['id' => $orderId])->execute();
        $ob = $bill(['shop_order_id' => $orderId]);
        $r = $notify($ob, 'test-pay-'.$ob->id);
        $ob->refresh();
        check($r === 'OK' && $ob->paid_at && ShopOrder::findOne($orderId)->paid_at, 'счёт заказа и заказ отмечены оплаченными');
    } else {
        echo "skip заказов нет\n";
    }

    echo "--- оплата заказа с частично оплаченным счётом\n";
    if ($orderId) {
        $db->createCommand()->update('shop_order', ['paid_at' => null], ['id' => $orderId])->execute();
        $db->createCommand()->update('shop_bill', ['closed_at' => time()], ['shop_order_id' => $orderId])->execute();
        $pb = $bill(['shop_order_id' => $orderId, 'amount' => 1000]);
        $p = new ShopPayment();
        $p->setAttributes(['is_debit' => 1, 'amount' => 400, 'currency_code' => 'RUB', 'comment' => 'tinkoff notify test'], false);
        $p->cms_site_id = Yii::$app->skeeks->site->id;
        $p->bills = [$pb->id];
        $p->save(false);
        $controller = new OrderController('order', Yii::$app);
        $method = new ReflectionMethod($controller, 'payBlockedMessage');
        $method->setAccessible(true);
        $msg = $method->invoke($controller, ShopOrder::findOne($orderId));
        check($msg && strpos($msg['text'], '600') !== false, 'частично оплаченный счёт заказа — в шлюз не ведём, остаток 600');
        $db->createCommand()->update('shop_bill', ['closed_at' => time()], ['id' => $pb->id])->execute();
        check($method->invoke($controller, ShopOrder::findOne($orderId)) === null, 'без оплаченных счетов — заказ уходит в шлюз как раньше');
    }
} catch (Throwable $e) {
    $tx->rollBack();
    echo "\n".$e->getMessage()."\n".$e->getFile().':'.$e->getLine()."\n";
    exit(1);
}
$tx->rollBack();
\skeeks\cms\shop\payment\PaymentAllocator::dropPending();

echo "\nall {$checks} checks passed\n";
