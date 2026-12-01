<?php
/**
 * @link https://cms.skeeks.com/
 * @copyright Copyright (c) 2010 SkeekS
 * @license https://cms.skeeks.com/license/
 * @author Semenov Alexander <semenov@skeeks.com>
 */

namespace skeeks\cms\shop\tinkoff\controllers;

use skeeks\cms\shop\models\ShopBill;
use skeeks\cms\shop\models\ShopPayment;
use skeeks\cms\shop\tinkoff\TinkoffPaysystemHandler;
use yii\base\Exception;
use yii\helpers\ArrayHelper;
use yii\helpers\Json;
use yii\web\Controller;
use YooKassa\Client;

/**
 * @author Semenov Alexander <semenov@skeeks.com>
 */
class TinkoffController extends Controller
{

    /**
     * @var bool
     */
    public $enableCsrfValidation = false;



    public function actionSuccess()
    {
        \Yii::info("Tinkoff success: " . print_r(\Yii::$app->request->get(), true), static::class);

        /**
         * @var $bill ShopBill
         */
        if (!$orderId = \Yii::$app->request->get('OrderId')) {
            throw new Exception('Bill not found');
        }

        if (!$bill = ShopBill::find()->where(['id' => $orderId])->one()) {
            throw new Exception('Bill not found');
        }

        // Счёт без заказа (счёт услуги) — обратно на страницу счёта.
        return $this->redirect($bill->shopOrder ? $bill->shopOrder->getUrl(\Yii::$app->request->get()) : $bill->url);
    }



    public function actionFail()
    {
        \Yii::warning("Tinkoff fail: " . print_r(\Yii::$app->request->get(), true), static::class);

        /**
         * @var $bill ShopBill
         */
        if (!$orderId = \Yii::$app->request->get('OrderId')) {
            throw new Exception('Bill not found');
        }

        if (!$bill = ShopBill::find()->where(['id' => $orderId])->one()) {
            throw new Exception('Bill not found');
        }

        print_r(\Yii::$app->request->get());
        die;

        return $this->redirect($shopOrder->getPublicUrl(\Yii::$app->request->get()));
    }

    public function actionNotify()
    {
        \Yii::info("actionNotify", static::class);

        // Тело запроса через Request: то же php://input, но его можно подставить в тесте.
        $json = \Yii::$app->request->getRawBody();
        \Yii::info("JSON: ".$json, static::class);

        try {

            if (!$json) {
                throw new Exception('От банка не пришли данные json.');
            }

            $data = Json::decode($json);

            if (!is_array($data) || empty($data['OrderId'])) {
                throw new Exception('Некорректны запрос от банка нет order id.');
            }

            /**
             * @var $shopBill ShopBill
             */
            if (!$shopBill = ShopBill::findOne($data['OrderId'])) {
                throw new Exception('Заказ не найден в базе.');
            }

            // Подлинность: подпись терминала этого счёта. До неё ничего не меняем.
            $handler = $shopBill->shopPaySystem ? $shopBill->shopPaySystem->handler : null;
            if (!$handler instanceof TinkoffPaysystemHandler) {
                throw new Exception("Уведомление по счёту №{$shopBill->id} отклонено: способ оплаты счёта — не Т-Банк.");
            }
            if ($reason = $handler->notificationError($data)) {
                throw new Exception("Уведомление по счёту №{$shopBill->id} отклонено: {$reason}.");
            }

            if ($shopBill->id != $data['OrderId']) {
                throw new Exception('Не совпадает номер заказа.');
            }

            $amount = $shopBill->money->amount * $shopBill->money->currency->subUnit;
            if ($amount != $data['Amount']) {
                throw new Exception('Не совпадает сумма заказа.');
            }

            if ($data['Status'] == "REFUNDED") {
                //todo:Доделать возврат
            }

            if ($data['Status'] == "REJECTED") {
                \Yii::info("Неуспешный платеж", static::class);

                $shopBill->closed_at = time();
                //$json
                //$shopBill->external_data = $shopBill->external_data;

                if (!$shopBill->save()) {
                    throw new Exception("Не обновился счет: ".print_r($shopBill->errors, true));
                }
            }

            if ($data['Status'] == "CONFIRMED") {
                \Yii::info("Успешный платеж", static::class);

                $paymentId = trim((string)ArrayHelper::getValue($data, 'PaymentId'));
                $db = \Yii::$app->db;
                $transaction = $db->beginTransaction();

                try {
                    // Банк повторяет уведомление, пока не получит OK: один платёж банка — один
                    // ShopPayment. Счёт блокируется, повтор ждёт и видит уже созданный платёж.
                    $db->createCommand('SELECT id FROM '.$db->quoteTableName(ShopBill::tableName()).' WHERE id = :id FOR UPDATE', [':id' => (int)$shopBill->id])->execute();
                    $shopBill->refresh();

                    // Повтор — только тот же платёж банка. Другой подтверждённый платёж по уже
                    // оплаченному счёту — реальные деньги: записываем отдельным платежом без
                    // привязки к счёту, бухгалтер увидит его в неразнесённых (переплата).
                    $existing = $paymentId !== '' ? ShopPayment::find()->andWhere(['external_id' => $paymentId, 'shop_pay_system_id' => $shopBill->shop_pay_system_id])->one() : null;
                    if (!$existing && $paymentId !== '') {
                        // Платёж прежней версии: PaymentId только в external_data, external_id
                        // пуст. Ищем среди платежей этого счёта и дописываем external_id.
                        $candidates = ShopPayment::find()
                            ->andWhere(['or',
                                ['id' => $shopBill->shop_payment_id ?: 0],
                                ['id' => \skeeks\cms\shop\models\ShopBill2payment::find()->select('shop_payment_id')->andWhere(['shop_bill_id' => $shopBill->id])],
                            ])
                            ->andWhere(['or', ['external_id' => null], ['external_id' => '']])
                            ->all();
                        foreach ($candidates as $candidate) {
                            $old = is_array($candidate->external_data) ? $candidate->external_data : (array)Json::decode((string)$candidate->external_data);
                            if ((string)ArrayHelper::getValue($old, 'PaymentId') === $paymentId) {
                                $candidate->external_id = $paymentId;
                                $candidate->updateAttributes(['external_id']);
                                $existing = $candidate;
                                break;
                            }
                        }
                    }
                    if ($existing) {
                        \Yii::info("Повтор уведомления по счёту №{$shopBill->id}, платёж банка {$paymentId}: уже учтён", static::class);
                        $transaction->commit();
                        $this->layout = false;
                        return "OK";
                    }
                    if ($shopBill->paid_at) {
                        $extra = new ShopPayment();
                        $extra->cms_user_id = $shopBill->cms_user_id;
                        $extra->cms_company_id = $shopBill->cms_company_id;
                        $extra->shop_pay_system_id = $shopBill->shop_pay_system_id;
                        $extra->shop_order_id = $shopBill->shop_order_id;
                        $extra->amount = $shopBill->amount;
                        $extra->currency_code = $shopBill->currency_code;
                        $extra->comment = "Повторная оплата по уже оплаченному счету №{$shopBill->id}: разберите (переплата или возврат)";
                        $extra->external_data = $data;
                        if ($paymentId !== '') {
                            $extra->external_id = $paymentId;
                        }
                        if (!$extra->save()) {
                            throw new Exception("Не сохранился платеж: ".print_r($extra->errors, true));
                        }
                        \Yii::warning("Повторная оплата по счёту №{$shopBill->id}, платёж банка {$paymentId}: записан платёж №{$extra->id} без привязки", static::class);
                        $transaction->commit();
                        $this->layout = false;
                        return "OK";
                    }

                    $payment = new ShopPayment();
                    $payment->cms_user_id = $shopBill->cms_user_id;
                    $payment->cms_company_id = $shopBill->cms_company_id;
                    $payment->shop_pay_system_id = $shopBill->shop_pay_system_id;
                    $payment->shop_order_id = $shopBill->shop_order_id;
                    $payment->amount = $shopBill->amount;
                    $payment->currency_code = $shopBill->currency_code;
                    $payment->comment = "Оплата по счету №{$shopBill->id} от ".\Yii::$app->formatter->asDate($shopBill->created_at);
                    $payment->external_data = $data;
                    if ($paymentId !== '') {
                        $payment->external_id = $paymentId;
                    }

                    if (!$payment->save()) {
                        throw new Exception("Не сохранился платеж: ".print_r($payment->errors, true));
                    }

                    $shopBill->isNotifyUpdate = false;
                    $shopBill->paid_at = time();
                    $shopBill->shop_payment_id = $payment->id;

                    if (!$shopBill->save()) {
                        throw new Exception("Не обновился счет: ".print_r($shopBill->errors, true));
                    }

                    // Счёт без заказа (счёт услуги CRM) — оплачен только счёт.
                    if ($shopOrder = $shopBill->shopOrder) {
                        $shopOrder->paid_at = time();
                        $shopOrder->save();
                    }

                    $transaction->commit();
                } catch (\Throwable $e) {
                    if ($transaction->getIsActive()) {
                        $transaction->rollBack();
                    }
                    \Yii::error($e->getMessage(), static::class);
                    return $e->getMessage();
                }

            }

        } catch (\Throwable $e) {
            \Yii::error($e->getMessage(), static::class);
            return $e->getMessage();
        }

        $this->layout = false;
        return "OK";
    }

}