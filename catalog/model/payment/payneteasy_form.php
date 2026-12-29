<?php

require_once DIR_SYSTEM . '../vendor/autoload.php';

use PaynetEasy\PaynetEasyApi\PaymentData\PaymentTransaction;
use PaynetEasy\PaynetEasyApi\PaymentData\Payment;
use PaynetEasy\PaynetEasyApi\PaymentData\Customer;
use PaynetEasy\PaynetEasyApi\PaymentData\BillingAddress;

use PaynetEasy\PaynetEasyApi\Util\Validator;
use PaynetEasy\PaynetEasyApi\PaymentData\QueryConfig;
use PaynetEasy\PaynetEasyApi\Transport\CallbackResponse;

use PaynetEasy\PaynetEasyApi\PaymentProcessor;
use PaynetEasy\PaynetEasyApi\Exception\ResponseException;

class ModelPaymentPayneteasyForm extends Model
{
    /**
     * Code of the exception about customer data that do not pass the checks of the gateway
     */
    const DATA_ERROR = 4220;

    /**
     * Code of the exception about settings of the module that do not allow a payment
     */
    const CONFIG_ERROR = 4221;

    /**
     * Seconds a started payment form is opened again instead of a new sale
     */
    const OPEN_ATTEMPT_SECONDS = 900;

    /**
     * Seconds an attempt that the gateway reports as processing or approved still counts for the
     * order: its form may be open in another tab long after it was started
     */
    const OTHER_ATTEMPT_SECONDS = 21600;

    /**
     * Code of the exception about the order lock held by another request
     */
    const LOCK_BUSY = 423;

    /**
     * Text of the note for the merchant about a payment with a result that is not known
     */
    const UNKNOWN_RESULT_NOTE = 'PaynetEasy: the result of the payment is not known yet. Check the payment in the PaynetEasy merchant interface.';

    /**
     * Seconds of the window in which a key (the order for customer requests, a signed notification)
     * causes not more than one gateway request
     */
    const WINDOW_SECONDS = 3;

    /**
     * Seconds under the order lock after which no more status requests about other attempts
     * are started: a parallel notification waits for the lock only 15 seconds
     */
    const LOCKED_STATUS_SECONDS = 20;

    /**
     * Time when this request took the order lock, 0 without the lock
     *
     * @var float
     */
    protected $lock_taken_at = 0;

    /**
     * Get payment method metadata
     *
     * @param       array       $address        Billing address
     * @param       float       $total          Order total
     *
     * @return      array
     */
    public function getMethod()
    {
        return array
        (
            'code'       => 'payneteasy_form',
            'title'      => $this->getModuleConfigValue('checkout_title'),
            'sort_order' => $this->getModuleConfigValue('sort_order')
        );
    }

    /**
     * Starts order processing.
     * Method executes query to PaynetEasy gateway and returns response from gateway.
     * After that user must be redirected to the Response::getRedirectUrl()
     *
     * @param       integer                         $order_id               Order ID
     * @param       string                          $redirect_url           Url for final payment processing
     *
     * @return      string                                                  Address of the payment form
     */
    public function startSale($order_id, $redirect_url)
    {
        // The table is brought up to date before the order lock is taken (the change of the table
        // takes a lock of its own)
        $this->ensurePaymentsTable();

        // A double click, "Back" and "Continue" again, two tabs: one request at a time,
        // and a form started a few minutes ago for the same amount is opened again
        $this->lockOrder($order_id);

        try
        {
            return $this->startLockedSale($order_id, $redirect_url);
        }
        finally
        {
            $this->unlockOrder($order_id);
        }
    }

    /**
     * Starts the sale of the order or returns the form of its open payment. Runs under the order lock.
     *
     * @param       integer     $order_id           Order ID
     * @param       string      $redirect_url       Url for final payment processing
     *
     * @return      string                          Address of the payment form
     */
    protected function startLockedSale($order_id, $redirect_url)
    {
        $this->load->model('checkout/order');

        $opencart_order     = $this->model_checkout_order->getOrder($order_id);

        $this->assertOwnOrder($opencart_order, $order_id);

        // A payment is started only for an order without a payment result
        if (!$this->isAwaitingPayment($opencart_order))
        {
            throw new ResponseException("Order with id '" . (int) $order_id . "' already has a payment result");
        }

        // Settings that do not allow a payment are the shop's problem, not the customer's data
        $this->assertSettings();

        $this->ensurePaymentsTable();
        $amount = $this->getOrderAmount($opencart_order);

        // An older attempt of the order may be approved while its return and its notification have
        // not been recorded: the order is paid with it, neither a new form nor an open one is given
        $processing = $this->checkOlderAttempts($opencart_order);

        $open = $this->db->query
        ("
            SELECT `paynet_id`, `form_url`
            FROM `" . DB_PREFIX . "payneteasy_form_payment`
            WHERE `client_id` = '" . (int) $order_id . "'
              AND `created` > '" . (time() - self::OPEN_ATTEMPT_SECONDS) . "'
              AND `amount` = '{$this->db->escape($amount)}'
              AND `currency` = '{$this->db->escape($opencart_order['currency_code'])}'
              AND (`final` IS NULL OR `final` = '')
            ORDER BY `created` DESC
            LIMIT 1
        ");
        // The form of an attempt the gateway has just reported as processing is opened again
        if (!empty($open->row['form_url']) && strpos($open->row['form_url'], 'https://') === 0 && in_array((string) $open->row['paynet_id'], $processing, true))
        {
            return $open->row['form_url'];
        }

        // Only a form the gateway still reports as open
        if (!empty($open->row['form_url']) && strpos($open->row['form_url'], 'https://') === 0)
        {
            // The lock is held too long: the open form is checked by the next request
            if ($this->isLockedTooLong())
            {
                throw new ResponseException("Order with id '" . (int) $order_id . "' has a payment that can not be checked now");
            }

            $transaction = $this->getPaynetTransaction($opencart_order);
            $transaction->getPayment()->setPaynetId($open->row['paynet_id']);
            $transaction->setStatus(PaymentTransaction::STATUS_PROCESSING);

            try
            {
                $response = $this->getPaymentProcessor()->executeQuery('status', $transaction);
                if ($transaction->isProcessing())
                {
                    return $open->row['form_url'];
                }
            }
            catch (\Throwable $e)
            {
                // No usable answer (also an approved answer about another operation, which the library
                // refuses): the attempt may be paid, so no new payment is started
                throw new ResponseException("Order with id '" . (int) $order_id . "' has a payment that can not be checked now");
            }

            // The attempt is approved: the order is paid with it (an approval of another operation,
            // a cancel of the sale, is checked by the shop)
            if ($transaction->isApproved())
            {
                if ($this->isSaleAnswer($response))
                {
                    $this->recordApprovedPayment($opencart_order, (string) $open->row['paynet_id']);
                }
                throw new ResponseException("Order with id '" . (int) $order_id . "' already has an approved payment");
            }

            if ($this->isSaleAnswer($response))
            {
                $this->rememberFinalStatus($order_id, (string) $open->row['paynet_id'], $transaction->getStatus());
            }
        }

        $paynet_transaction = $this->getPaynetTransaction($opencart_order, $redirect_url);

        try
        {
            $response = $this
                ->getPaymentProcessor()
                ->executeQuery('sale-form', $paynet_transaction)
            ;
        }
        catch (\Throwable $e)
        {
            // Another attempt of the order may still be paid (its form is open in another tab):
            // the order is cancelled when it has none
            if (!$this->hasOtherOpenAttempt($opencart_order, ''))
            {
                $this->cancelOrder($opencart_order, "Order '{$order_id}' cancelled, error occured");
            }
            elseif ($this->countOrderNotes($order_id, 'PaynetEasy: a new payment was not started%') == 0)
            {
                $this->addOrderNote($order_id, 0, 'PaynetEasy: a new payment was not started, another payment of the order is open');
            }

            // Nothing was sent: the customer data did not pass the checks of the gateway
            if ($e instanceof \PaynetEasy\PaynetEasyApi\Exception\ValidationException
                && strlen((string) $paynet_transaction->getPayment()->getPaynetId()) === 0)
            {
                throw new \PaynetEasy\PaynetEasyApi\Exception\ValidationException($e->getMessage(), self::DATA_ERROR);
            }
            throw $e;
        }

        $this->savePaymentIds($paynet_transaction->getPayment(), (string) $response->getRedirectUrl(), $amount, $opencart_order['currency_code']);

        return (string) $response->getRedirectUrl();
    }

    /**
     * Finish order processing.
     * Method checks callback data and returns object with them.
     * After that order processing result can be displayed.
     *
     * @param       integer     $order_id           Order ID
     * @param       array       $callback_data      Callback data from Paynet
     * @param       boolean     $customer_return    The customer comes back from the payment form (both kinds of request are handled alike)
     *
     * @return      CallbackResponse|null           Callback object, null if the order already has a payment result
     */
    public function finishSale($order_id, array $callback_data, $customer_return = false)
    {
        // The customer may come back while the payment is still processing (3-D Secure,
        // bank processing), and the gateway may notify about it: such a request leaves the
        // order as it is
        $this->getPaymentProcessor()->setCustomerReturnProcessingAllowed(true);

        // The table is brought up to date before the order lock is taken
        $this->ensurePaymentsTable();

        // The customer return and the gateway callback may come at the same time:
        // the order is checked and updated by one request at a time
        $this->lockOrder($order_id);

        try
        {
            return $this->finishLockedSale($order_id, $callback_data, (bool) $customer_return);
        }
        finally
        {
            $this->unlockOrder($order_id);
        }
    }

    /**
     * Checks callback data and updates the order. Runs under the order lock.
     *
     * @param       integer     $order_id           Order ID
     * @param       array       $callback_data      Callback data from Paynet
     * @param       boolean     $customer_return    The customer comes back from the payment form
     *
     * @return      CallbackResponse|null           Callback object, null if the order already has a payment result
     */
    protected function finishLockedSale($order_id, array $callback_data, $customer_return = false)
    {
        $this->load->model('checkout/order');

        $opencart_order     = $this->model_checkout_order->getOrder($order_id);

        $this->assertOwnOrder($opencart_order, $order_id);

        // A signed notification of the gateway about another operation of a payment of the order (a
        // refund, a chargeback, a cancel) is not the result of the payment: the order is not changed,
        // the merchant gets a note. The customer return has no operation.
        $type = isset($callback_data['type']) && is_scalar($callback_data['type']) ? strtolower(trim((string) $callback_data['type'])) : '';
        if (    !$customer_return && in_array($type, array('reversal', 'chargeback', 'cancel', 'void'), true)
            &&  $this->hasGatewaySignature($order_id, $callback_data) && $this->isPaymentOfOrder($order_id, $callback_data))
        {
            $this->noteOtherOperation($opencart_order, $callback_data, $type);

            return null;
        }

        // Only an order waiting for payment changes its state,
        // the request data is not used for other orders
        if (!$this->isAwaitingPayment($opencart_order))
        {
            $this->noteUnexpectedPayment($opencart_order, $callback_data);

            return null;
        }

        $callback_response  = new CallbackResponse($callback_data);

        $paynet_transaction = $this->getPaynetTransaction($opencart_order);
        $paynet_transaction->setStatus(PaymentTransaction::STATUS_PROCESSING);
        $this->loadPaymentIds(
            $paynet_transaction->getPayment(),
            isset($callback_data['orderid']) ? (string) $callback_data['orderid'] : ''
        );

        // Invalid data: the exception is passed on, the order is not changed
        $callback_response = $this
            ->getPaymentProcessor()
            ->processCustomerReturn($callback_response, $paynet_transaction)
        ;

        // The payment is not finished yet: the order waits for the result
        if ($paynet_transaction->isProcessing())
        {
            return $callback_response;
        }

        if (!$paynet_transaction->isApproved())
        {
            // The status of the return or the notification has passed the signature check of the library
            $this->rememberFinalStatus($order_id, (string) $paynet_transaction->getPayment()->getPaynetId(), $paynet_transaction->getStatus(), true);
        }

        // A declined attempt does not cancel the order while another attempt of the order
        // is still open (the customer may pay in the other tab)
        if (!$paynet_transaction->isApproved() && $this->hasOtherOpenAttempt($opencart_order, (string) $paynet_transaction->getPayment()->getPaynetId()))
        {
            // One note for a payment: a repeated return or notification adds no more
            $prefix = $this->getPaymentNotePrefix($paynet_transaction->getPayment()->getPaynetId());
            if ($this->countOrderNotes($opencart_order['order_id'], $prefix . '%another payment of the order is open') == 0)
            {
                $this->addOrderNote(
                    $opencart_order['order_id'],
                    0,
                    $prefix . $paynet_transaction->getStatus() . ', another payment of the order is open'
                );
            }

            return $callback_response;
        }

        if ($paynet_transaction->isApproved())
        {
            $this->completeOrder($opencart_order);
            $this->addOrderNote(
                $opencart_order['order_id'],
                $this->getModuleConfigValue('order_success_status'),
                $this->getPaymentNotePrefix($paynet_transaction->getPayment()->getPaynetId()) . 'approved'
            );
        }
        else
        {
            // The error text of the request is not signed by the gateway: the history gets
            // the signed payment id and status only
            $this->cancelOrder(
                $opencart_order,
                $this->getPaymentNotePrefix($paynet_transaction->getPayment()->getPaynetId()) . $paynet_transaction->getStatus()
            );
        }

        return $callback_response;
    }

    /**
     * Adds a note to the history of an order that already has a payment result,
     * when the gateway reports one more approved payment of this order.
     * Invalid data and repeated reports of a known payment add nothing.
     *
     * @param       array       $opencart_order     OpenCart order
     * @param       array       $callback_data      Callback data from Paynet
     */
    protected function noteUnexpectedPayment(array $opencart_order, array $callback_data)
    {
        try
        {
            $paynet_transaction = $this->getPaynetTransaction($opencart_order);
            $paynet_transaction->setStatus(PaymentTransaction::STATUS_PROCESSING);
            $this->loadPaymentIds(
                $paynet_transaction->getPayment(),
                isset($callback_data['orderid']) && is_scalar($callback_data['orderid']) ? (string) $callback_data['orderid'] : ''
            );

            $this
                ->getPaymentProcessor()
                ->processCustomerReturn(new CallbackResponse($callback_data), $paynet_transaction)
            ;
        }
        catch (\Throwable $e)
        {
            // An approval that can not be checked now is checked again later (only a request
            // that passed the signature check gets this far)
            if ($this->isTemporaryFailure($e))
            {
                throw $e;
            }
            return;
        }

        $order_id   = (int) $opencart_order['order_id'];
        $paynet_id  = (string) $paynet_transaction->getPayment()->getPaynetId();

        if (!$paynet_transaction->isApproved() || !ctype_digit($paynet_id))
        {
            return;
        }

        $prefix = $this->getPaymentNotePrefix($paynet_id);

        // The payment is the one that paid the order, or it is already noted
        if ($this->countOrderNotes($order_id, $prefix . '%') > 0)
        {
            return;
        }

        // Orders paid by an older version of the module have no note of the payment:
        // an order with a single payment attempt was paid by this attempt
        $is_paid = (int) $opencart_order['order_status_id'] === (int) $this->getModuleConfigValue('order_success_status');

        if (    $is_paid
            &&  $this->countOrderNotes($order_id, $this->getPaymentNotePrefix('%') . 'approved') == 0
            &&  $this->countPaymentAttempts($order_id) <= 1)
        {
            return;
        }

        $this->addOrderNote(
            $order_id,
            $opencart_order['order_status_id'],
            $prefix . 'was approved, but the order already had a payment result. ' .
            'The order status was not changed, check the payment.'
        );

        $this->log->write("PaynetEasy: payment {$paynet_id} approved for order {$order_id}, which already had a payment result");
    }

    /**
     * True, if the order has another attempt started less than OTHER_ATTEMPT_SECONDS
     * ago that the gateway reports as processing or approved. An attempt whose status
     * is not known counts as open.
     *
     * @param       array       $opencart_order     OpenCart order
     * @param       string      $paynet_id          The declined attempt
     *
     * @return      boolean
     */
    protected function hasOtherOpenAttempt(array $opencart_order, $paynet_id)
    {
        $this->ensurePaymentsTable();

        $attempts = $this->db->query
        ("
            SELECT `paynet_id`
            FROM `" . DB_PREFIX . "payneteasy_form_payment`
            WHERE `client_id` = '" . (int) $opencart_order['order_id'] . "'
              AND `paynet_id` <> '{$this->db->escape($paynet_id)}'
              AND `created` > '" . (time() - self::OTHER_ATTEMPT_SECONDS) . "'
              AND (`final` IS NULL OR `final` = '')
            ORDER BY `created` DESC
            LIMIT 6
        ");

        // More attempts than are checked: an older one may be open (attempts already known to
        // be declined are not counted)
        if (count($attempts->rows) > 5)
        {
            return true;
        }

        foreach ($attempts->rows as $row)
        {
            // The lock is held too long: an attempt that is not checked may still be paid
            if ($this->isLockedTooLong())
            {
                return true;
            }

            $transaction = $this->getPaynetTransaction($opencart_order);
            $transaction->getPayment()->setPaynetId($row['paynet_id']);
            $transaction->setStatus(PaymentTransaction::STATUS_PROCESSING);

            try
            {
                $response = $this->getPaymentProcessor()->executeQuery('status', $transaction);
            }
            catch (\Throwable $e)
            {
                // Declined or filtered is final; any other failure (also an error answer, or an approved answer
                // about another operation, which the library refuses): the attempt may still be paid
                if (in_array($transaction->getStatus(), array(PaymentTransaction::STATUS_DECLINED, PaymentTransaction::STATUS_FILTERED), true))
                {
                    continue;
                }
                return true;
            }

            if ($transaction->isApproved() || $transaction->isProcessing())
            {
                return true;
            }

            if ($this->isSaleAnswer($response))
            {
                $this->rememberFinalStatus($opencart_order['order_id'], (string) $row['paynet_id'], $transaction->getStatus());
            }
        }

        return false;
    }

    /**
     * Adds the columns of later versions to the attempts table
     */
    protected function ensurePaymentsTable()
    {
        static $checked = false;
        if ($checked)
        {
            return;
        }

        if ($this->hasPaymentsColumn('created') && $this->hasPaymentsColumn('final'))
        {
            $checked = true;
            return;
        }

        // Two requests right after an update change the table one after the other
        $table = DB_PREFIX . 'payneteasy_form_payment';
        $lock  = $this->db->escape(substr(DB_DATABASE . '.' . DB_PREFIX, 0, 30) . 'payneteasy_schema');
        if ((int) $this->db->query("SELECT GET_LOCK('{$lock}', 10) AS `locked`")->row['locked'] !== 1)
        {
            throw new RuntimeException('The table of the payment attempts is being changed by another request', self::LOCK_BUSY);
        }

        try
        {
            if (!$this->hasPaymentsColumn('created'))
            {
                $this->db->query("ALTER TABLE `{$table}` ADD `created` INT UNSIGNED NOT NULL DEFAULT 0, ADD `form_url` VARCHAR(1024) NULL, ADD `amount` VARCHAR(32) NULL, ADD `currency` CHAR(3) NULL, ADD KEY `client_id` (`client_id`)");
            }
            // The final status of an attempt that the gateway has reported (declined or filtered)
            if (!$this->hasPaymentsColumn('final'))
            {
                $this->db->query("ALTER TABLE `{$table}` ADD `final` VARCHAR(16) NULL");
            }
        }
        finally
        {
            $this->db->query("SELECT RELEASE_LOCK('{$lock}')");
        }

        $checked = true;
    }

    /**
     * True, if the attempts table has the column
     *
     * @param       string      $column         Column name
     *
     * @return      boolean
     */
    protected function hasPaymentsColumn($column)
    {
        return (bool) $this->db->query("SHOW COLUMNS FROM `" . DB_PREFIX . "payneteasy_form_payment` LIKE '{$this->db->escape($column)}'")->num_rows;
    }

    /**
     * Keeps the final status of an attempt (declined or filtered; an error only when the gateway
     * has signed it): it is not asked again and does not count as an attempt that may still be paid
     *
     * @param       integer     $order_id       Order ID
     * @param       string      $paynet_id      PaynetEasy payment id
     * @param       string      $status         Status of the attempt
     * @param       boolean     $signed         The status comes from a request signed by the gateway
     */
    protected function rememberFinalStatus($order_id, $paynet_id, $status, $signed = false)
    {
        $final = array(PaymentTransaction::STATUS_DECLINED, PaymentTransaction::STATUS_FILTERED);
        if ($signed)
        {
            $final[] = PaymentTransaction::STATUS_ERROR;
        }

        if (!in_array($status, $final, true) || !ctype_digit((string) $paynet_id))
        {
            return;
        }

        try
        {
            $this->ensurePaymentsTable();
            $this->db->query
            ("
                UPDATE `" . DB_PREFIX . "payneteasy_form_payment`
                SET `final` = '{$this->db->escape($status)}'
                WHERE `client_id` = '" . (int) $order_id . "'
                  AND `paynet_id` = '{$this->db->escape((string) $paynet_id)}'
            ");
        }
        catch (\Throwable $e)
        {
            // Only a saving of requests: the attempt is asked again next time
        }
    }

    /**
     * Asks the gateway for the older attempts of the order that may still be paid, before a new
     * payment is started. An approved one pays the order; one that can not be checked now
     * stops the new payment (it may be paid).
     *
     * @param       array       $opencart_order     OpenCart order
     *
     * @return      array                           Gateway ids of the attempts the gateway reports as processing
     *
     * @throws      ResponseException               The order is paid now, or an attempt can not be checked
     */
    protected function checkOlderAttempts(array $opencart_order)
    {
        $processing = array();

        $order_id = (int) $opencart_order['order_id'];

        $attempts = $this->db->query
        ("
            SELECT `paynet_id`
            FROM `" . DB_PREFIX . "payneteasy_form_payment`
            WHERE `client_id` = '{$order_id}'
              AND `created` > '" . (time() - self::OTHER_ATTEMPT_SECONDS) . "'
              AND (`final` IS NULL OR `final` = '')
            ORDER BY `created` DESC
            LIMIT 6
        ");

        // Five attempts are checked at a time (their final statuses are kept, so the next request goes
        // on with the older ones); an attempt that is not checked yet may be paid
        foreach (array_slice($attempts->rows, 0, 5) as $row)
        {
            // The lock is held too long: the next request goes on with the attempts not checked
            if ($this->isLockedTooLong())
            {
                throw new ResponseException("Order with id '{$order_id}' has a payment that can not be checked now");
            }

            $paynet_id   = (string) $row['paynet_id'];
            $transaction = $this->getPaynetTransaction($opencart_order);
            $transaction->getPayment()->setPaynetId($paynet_id);
            $transaction->setStatus(PaymentTransaction::STATUS_PROCESSING);

            try
            {
                $response = $this->getPaymentProcessor()->executeQuery('status', $transaction);
            }
            catch (\Throwable $e)
            {
                // An answer that did not pass the checks (also an error answer with a declined status,
                // and an approved answer about a cancel, a void or a refund, which the library refuses)
                // does not show that the sale was declined: it may be paid
                throw new ResponseException("Order with id '{$order_id}' has a payment that can not be checked now");
            }

            // The library has checked the amount and the currency of the approval: an approval of
            // the sale itself (not of a cancel of it) pays the order
            if ($transaction->isApproved() && $this->isSaleAnswer($response))
            {
                $this->recordApprovedPayment($opencart_order, $paynet_id);
                throw new ResponseException("Order with id '{$order_id}' already has an approved payment");
            }

            if ($transaction->isApproved())
            {
                // Approved operation that is not the sale: the shop checks the payment
                throw new ResponseException("Order with id '{$order_id}' has a payment that must be checked");
            }

            // An answer about another operation (a refund or a cancel, declined or still processing)
            // says nothing about the sale, which may be paid: the shop checks it
            if (!$this->isSaleAnswer($response))
            {
                throw new ResponseException("Order with id '{$order_id}' has a payment that must be checked");
            }

            if ($transaction->isProcessing())
            {
                $processing[] = $paynet_id;
                continue;
            }

            // A decline of the sale itself is final
            $this->rememberFinalStatus($order_id, $paynet_id, $transaction->getStatus());
        }

        if (count($attempts->rows) > 5)
        {
            throw new ResponseException("Order with id '{$order_id}' has more payments than can be checked now");
        }

        return $processing;
    }

    /**
     * True, if the status answer is about the sale itself (an answer without the operation is the sale)
     *
     * @param       mixed       $response       Status answer
     *
     * @return      boolean
     */
    protected function isSaleAnswer($response)
    {
        if (!is_object($response) && !is_array($response))
        {
            return false;
        }

        $type = isset($response['transaction-type']) && is_scalar($response['transaction-type']) ? strtolower(trim((string) $response['transaction-type'])) : '';

        return $type === '' || $type === 'sale';
    }

    /**
     * Records the order as paid by an attempt the gateway has approved, when the order still waits
     * for payment
     *
     * @param       array       $opencart_order     OpenCart order
     * @param       string      $paynet_id          PaynetEasy payment id
     */
    protected function recordApprovedPayment(array $opencart_order, $paynet_id)
    {
        if (!$this->isAwaitingPayment($opencart_order) || !ctype_digit((string) $paynet_id))
        {
            return;
        }

        // The library checks the approved amount only against a positive amount of the order
        if ((float) $this->getOrderAmount($opencart_order) <= 0)
        {
            throw new ResponseException("Order with id '" . (int) $opencart_order['order_id'] . "' has an approved payment that must be checked");
        }

        try
        {
            $this->completeOrder($opencart_order);
        }
        catch (\Throwable $e)
        {
            // The payment is approved at the gateway: the customer is not asked to pay again, the
            // return or the notification records it
            $this->log->write('PaynetEasy: the approved payment ' . $paynet_id . ' of order ' . (int) $opencart_order['order_id'] . ' could not be recorded: ' . get_class($e));
            throw new ResponseException("Order with id '" . (int) $opencart_order['order_id'] . "' has an approved payment that could not be recorded");
        }

        // The order is paid: a failure of the note does not make it a failed start
        try
        {
            $this->addOrderNote(
                $opencart_order['order_id'],
                $this->getModuleConfigValue('order_success_status'),
                $this->getPaymentNotePrefix($paynet_id) . 'approved'
            );
            $this->log->write("PaynetEasy: payment {$paynet_id} of order " . (int) $opencart_order['order_id'] . " was found approved before a new payment");
        }
        catch (\Throwable $e)
        {
            // The status of the order shows the payment
        }
    }

    /**
     * Adds a note about a signed notification of another operation of a payment (refund,
     * chargeback, cancel): once for the payment, the operation and its status
     *
     * @param       array       $opencart_order     OpenCart order
     * @param       array       $callback_data      Request fields
     * @param       string      $type               Operation of the notification
     */
    protected function noteOtherOperation(array $opencart_order, array $callback_data, $type)
    {
        $order_id  = (int) $opencart_order['order_id'];
        // The same id as the signature check takes (orderid or paynet-order-id)
        $paynet_id = preg_replace('/\D/', '', (string) (new CallbackResponse($callback_data))->getPaymentPaynetId());
        $status    = isset($callback_data['status']) && is_scalar($callback_data['status']) ? preg_replace('/[^a-z_-]/i', '', (string) $callback_data['status']) : '';
        $type      = preg_replace('/[^a-z_-]/', '', $type);
        // Not the beginning of the notes about the payment itself ("PaynetEasy: payment <id> ..."). The
        // operation is not part of the signature: the note tells what the notification names.
        $note      = "PaynetEasy: a notification about payment {$paynet_id} names the operation '{$type}' with status '{$status}'. " .
                     'The order was not changed, check the payment in the PaynetEasy merchant interface.';

        if ($this->countOrderNotes($order_id, $note) == 0)
        {
            // The note is shown with the present status of the order
            $this->addOrderNote($order_id, (int) $opencart_order['order_status_id'], $note);
        }

        $this->log->write("PaynetEasy: {$type} notification of payment {$paynet_id} for order " . (int) $order_id . ", status '{$status}', the order was not changed");
    }

    /**
     * Checks the settings the payment needs
     *
     * @throws      RuntimeException        A setting is missing or wrong (its name, not its value, is told)
     */
    protected function assertSettings()
    {
        foreach (array('login', 'signing_key', 'end_point') as $key)
        {
            if (trim((string) $this->getModuleConfigValue($key)) === '')
            {
                throw new RuntimeException("PaynetEasy setting '{$key}' is empty", self::CONFIG_ERROR);
            }
        }

        $url_key = (string) $this->getModuleConfigValue('gateway_mode') === 'production' ? 'production_gateway' : 'sandbox_gateway';
        if (!Validator::validateByRule((string) $this->getModuleConfigValue($url_key), Validator::HTTPS_URL, false))
        {
            throw new RuntimeException("PaynetEasy setting '{$url_key}' is not an https address", self::CONFIG_ERROR);
        }
    }

    /**
     * Beginning of an order history note about a gateway payment
     *
     * @param       string      $paynet_id      PaynetEasy payment id
     *
     * @return      string
     */
    protected function getPaymentNotePrefix($paynet_id)
    {
        return "PaynetEasy: payment {$paynet_id} ";
    }

    /**
     * Number of order history notes that match the pattern
     *
     * @param       integer     $order_id       Order ID
     * @param       string      $pattern        LIKE pattern of the note
     *
     * @return      integer
     */
    protected function countOrderNotes($order_id, $pattern)
    {
        $result = $this->db->query
        ("
            SELECT COUNT(*) AS `total`
            FROM `" . DB_PREFIX . "order_history`
            WHERE `order_id` = '" . (int) $order_id . "'
              AND `comment` LIKE '{$this->db->escape($pattern)}'
        ");

        return (int) $result->row['total'];
    }

    /**
     * Number of payment attempts of the order
     *
     * @param       integer     $order_id       Order ID
     *
     * @return      integer
     */
    protected function countPaymentAttempts($order_id)
    {
        $result = $this->db->query
        ("
            SELECT COUNT(*) AS `total`
            FROM `" . DB_PREFIX . "payneteasy_form_payment`
            WHERE `client_id` = '" . (int) $order_id . "'
        ");

        return (int) $result->row['total'];
    }

    /**
     * Adds a note to the order history. The order status and stock
     * are not changed, the customer is not notified.
     *
     * @param       integer     $order_id       Order ID
     * @param       integer     $status_id      Order status shown with the note
     * @param       string      $comment        Note
     */
    protected function addOrderNote($order_id, $status_id, $comment)
    {
        // OpenCart shows a note in the order history only with an existing status: an order that
        // waits for payment (status 0) gets the note with the default status of new orders. The
        // customer does not see it (notify = 0), the status of the order is not changed.
        if ((int) $status_id === 0)
        {
            $status_id = (int) $this->getConfigValue('config_order_status_id');
        }

        $this->db->query
        ("
            INSERT INTO `" . DB_PREFIX . "order_history`
            SET `order_id`        = '" . (int) $order_id . "',
                `order_status_id` = '" . (int) $status_id . "',
                `notify`          = '0',
                `comment`         = '{$this->db->escape($comment)}',
                `date_added`      = NOW()
        ");
    }

    /**
     * Takes the lock of the order, waits for it up to 15 seconds
     *
     * @param       integer     $order_id       Order ID
     *
     * @throws      RuntimeException            The lock is held by another request
     */
    protected function lockOrder($order_id)
    {
        $result = $this->db->query("SELECT GET_LOCK('{$this->db->escape($this->getOrderLockName($order_id))}', 15) AS `locked`");

        if ((int) $result->row['locked'] !== 1)
        {
            throw new RuntimeException("Order '" . (int) $order_id . "' is being processed by another request", self::LOCK_BUSY);
        }

        $this->lock_taken_at = microtime(true);
    }

    /**
     * Releases the lock of the order
     *
     * @param       integer     $order_id       Order ID
     */
    protected function unlockOrder($order_id)
    {
        $this->db->query("SELECT RELEASE_LOCK('{$this->db->escape($this->getOrderLockName($order_id))}')");

        $this->lock_taken_at = 0;
    }

    /**
     * True, if this request has held the order lock longer than LOCKED_STATUS_SECONDS
     *
     * @return      boolean
     */
    protected function isLockedTooLong()
    {
        return $this->lock_taken_at > 0 && microtime(true) - $this->lock_taken_at >= self::LOCKED_STATUS_SECONDS;
    }

    /**
     * Name of the order lock, unique for the shop database
     *
     * @param       integer     $order_id       Order ID
     *
     * @return      string
     */
    protected function getOrderLockName($order_id)
    {
        return substr(DB_DATABASE . '.' . DB_PREFIX, 0, 30) . 'payneteasy_order_' . (int) $order_id;
    }

    /**
     * True, if the request carries the gateway signature for this order: the status, the payment
     * id and the order id are signed with the key of the shop. A request without it is not
     * from the gateway.
     *
     * @param       integer     $order_id           Order ID of the address
     * @param       array       $callback_data      Request fields
     *
     * @return      boolean
     */
    public function isSignedRequest($order_id, array $callback_data)
    {
        try
        {
            if (!$this->hasGatewaySignature($order_id, $callback_data))
            {
                return false;
            }

            $response = new CallbackResponse($callback_data);

            // The signed ids are joined without a separator: the payment must be one of this order
            try
            {
                $this->ensurePaymentsTable();
                $known = $this->db->query
                ("
                    SELECT COUNT(*) AS `total`
                    FROM `" . DB_PREFIX . "payneteasy_form_payment`
                    WHERE `client_id` = '" . (int) $order_id . "'
                      AND `paynet_id` = '{$this->db->escape((string) $response->getPaymentPaynetId())}'
                ");
            }
            catch (\Throwable $e)
            {
                // The attempts can not be read now: the signature is valid, the gateway sends it again
                return true;
            }

            return (int) $known->row['total'] > 0;
        }
        catch (\Throwable $e)
        {
            return false;
        }
    }

    /**
     * True, if the payment named by the request is an attempt of the order. A failure of the database
     * is not an answer: it is passed on (the gateway repeats the notification).
     *
     * @param       integer     $order_id           Order ID
     * @param       array       $callback_data      Request fields
     *
     * @return      boolean
     */
    protected function isPaymentOfOrder($order_id, array $callback_data)
    {
        $paynet_id = (string) (new CallbackResponse($callback_data))->getPaymentPaynetId();
        if (!ctype_digit($paynet_id))
        {
            return false;
        }

        $known = $this->db->query
        ("
            SELECT COUNT(*) AS `total`
            FROM `" . DB_PREFIX . "payneteasy_form_payment`
            WHERE `client_id` = '" . (int) $order_id . "'
              AND `paynet_id` = '{$this->db->escape($paynet_id)}'
        ");

        return (int) $known->row['total'] > 0;
    }

    /**
     * True, if the status, the payment id and the order id of the request are signed with the key
     * of the shop for this order (the payment id is not checked against the attempts of the order)
     *
     * @param       integer     $order_id           Order ID of the address
     * @param       array       $callback_data      Request fields
     *
     * @return      boolean
     */
    public function hasGatewaySignature($order_id, array $callback_data)
    {
        try
        {
            $response = new CallbackResponse($callback_data);
            $key      = (string) $this->getModuleConfigValue('signing_key');
            $control  = (string) $response->getControlCode();

            return  $key !== ''
                &&  (string) $response->getPaymentClientId() === (string) (int) $order_id
                &&  $control !== ''
                &&  hash_equals(sha1($response->getStatus() . $response->getPaymentPaynetId() .
                                     $response->getPaymentClientId() . $key), $control);
        }
        catch (\Throwable $e)
        {
            return false;
        }
    }

    /**
     * Return token of the order: the first 32 hex digits of HMAC-SHA256("return:" + order id) with
     * the control key. Nothing is stored; a new control key makes the old tokens invalid.
     *
     * @param       integer     $order_id       Order ID
     *
     * @return      string                      Token, '' when the control key is not set
     */
    public function getReturnToken($order_id)
    {
        $key = (string) $this->getModuleConfigValue('signing_key');

        return $key === '' ? '' : substr(hash_hmac('sha256', 'return:' . (int) $order_id, $key), 0, 32);
    }

    /**
     * True, if the token is the return token of the order
     *
     * @param       integer     $order_id       Order ID
     * @param       string      $token          Token from the request
     *
     * @return      boolean
     */
    public function isValidReturnToken($order_id, $token)
    {
        $expected = $this->getReturnToken($order_id);

        return  $expected !== ''
            &&  is_string($token)
            &&  preg_match('/^[0-9a-f]{32}$/', $token) === 1
            &&  hash_equals($expected, $token);
    }

    /**
     * Takes the window of the key: false when the key was taken less than WINDOW_SECONDS ago or
     * another request is taking it right now. The time is kept in the cache of OpenCart. When the
     * window can not be read the request is not limited.
     *
     * @param       string      $key        'order.<id>' or 'sig.<id>.<hash of the signature>'
     *
     * @return      boolean
     */
    public function claimWindow($key)
    {
        $key  = preg_replace('/[^a-z0-9._]/', '', strtolower((string) $key));
        $lock = $this->db->escape(substr(DB_DATABASE . '.' . DB_PREFIX, 0, 30) . 'payneteasy_w_' . substr(sha1($key), 0, 16));

        try
        {
            // The window is read and written by one request at a time; a request that finds it
            // being taken does not wait
            if ((int) $this->db->query("SELECT GET_LOCK('{$lock}', 0) AS `locked`")->row['locked'] !== 1)
            {
                return false;
            }
        }
        catch (\Throwable $e)
        {
            return true;
        }

        try
        {
            $cache_key = 'payneteasy.window.' . $key;
            $now       = microtime(true);
            $last      = $this->cache->get($cache_key);

            if (is_numeric($last) && $now >= (float) $last && $now - (float) $last < self::WINDOW_SECONDS)
            {
                return false;
            }

            $this->cache->set($cache_key, sprintf('%.3F', $now));

            return true;
        }
        catch (\Throwable $e)
        {
            return true;
        }
        finally
        {
            try
            {
                $this->db->query("SELECT RELEASE_LOCK('{$lock}')");
            }
            catch (\Throwable $e)
            {
                // The lock ends with the connection
            }
        }
    }

    /**
     * True, if the signed request could not be processed now and the result may still come:
     * the order lock is busy, the status request failed or the gateway does not confirm
     * the approval yet. Data that do not match the payment are final.
     *
     * @param       \Throwable      $exception
     *
     * @return      boolean
     */
    public function isTemporaryFailure(\Throwable $exception)
    {
        if ($exception instanceof RuntimeException && $exception->getCode() === self::LOCK_BUSY)
        {
            return true;
        }

        // A failure of the database (PHP 8.1+ throws it): the result may still be recorded
        if ($exception instanceof \mysqli_sql_exception || $exception instanceof \PDOException)
        {
            return true;
        }

        if (!$exception instanceof \PaynetEasy\PaynetEasyApi\Exception\ValidationException)
        {
            // Not a check of the data: a failure of the shop or of the request
            return !$exception instanceof ResponseException && !$exception instanceof RuntimeException;
        }

        // The status request did not go through
        if ($exception->getPrevious() !== null)
        {
            return true;
        }

        // The gateway does not report the payment as approved yet. An error answer to the status
        // request lists all fields, the status among them: it is temporary too. A lost approval
        // costs more than a few repeated notifications.
        return (bool) preg_match('/not confirmed by the gateway: (.*, )?status(,|$)/', $exception->getMessage());
    }

    /**
     * Adds the note about a payment with a result that is not known, once for the order
     *
     * @param       integer     $order_id       Order ID
     */
    public function noteUnknownResult($order_id)
    {
        try
        {
            // Under the lock of the order: the gateway notification may give the result right now
            $this->lockOrder($order_id);
        }
        catch (\Throwable $e)
        {
            return;
        }

        try
        {
            $this->load->model('checkout/order');
            $opencart_order = $this->model_checkout_order->getOrder($order_id);

            if (    !empty($opencart_order)
                &&  $this->isAwaitingPayment($opencart_order)
                &&  $this->countOrderNotes($order_id, self::UNKNOWN_RESULT_NOTE) == 0)
            {
                $this->addOrderNote($order_id, 0, self::UNKNOWN_RESULT_NOTE);
            }
        }
        catch (\Throwable $e)
        {
            $this->log->write('PaynetEasy: the note for the merchant was not added to order ' . (int) $order_id);
        }
        finally
        {
            $this->unlockOrder($order_id);
        }
    }

    /**
     * True, if the order has got a payment result (it does not wait for payment any more)
     *
     * @param       integer     $order_id       Order ID
     *
     * @return      boolean
     */
    public function hasPaymentResult($order_id)
    {
        $this->load->model('checkout/order');
        $opencart_order = $this->model_checkout_order->getOrder($order_id);

        return !empty($opencart_order) && !$this->isAwaitingPayment($opencart_order);
    }

    /**
     * True, if the gateway approved a payment of the order after the order got its result:
     * the order history has the note about it
     *
     * @param       integer     $order_id       Order ID
     *
     * @return      boolean
     */
    public function hasLateApproval($order_id)
    {
        return $this->countOrderNotes($order_id, $this->getPaymentNotePrefix('%') . 'was approved, but the order already had a payment result%') > 0;
    }

    /**
     * Result of the order for the page of a start that was refused: 'paid', 'failed',
     * 'missing' (no such order of this module) or 'unknown' (the result may still come)
     *
     * @param       integer     $order_id       Order ID
     *
     * @return      string
     */
    public function getStartRefusalKind($order_id)
    {
        $this->load->model('checkout/order');
        $opencart_order = $this->model_checkout_order->getOrder($order_id);

        if (empty($opencart_order) || !isset($opencart_order['payment_code']) || $opencart_order['payment_code'] !== 'payneteasy_form')
        {
            return 'missing';
        }

        $status = (int) $opencart_order['order_status_id'];

        if ($status === (int) $this->getModuleConfigValue('order_success_status'))
        {
            return 'paid';
        }

        if ($status === (int) $this->getModuleConfigValue('order_failure_status'))
        {
            return 'failed';
        }

        return 'unknown';
    }

    /**
     * Checks that the order exists and is paid with this payment method
     *
     * @param       array|false     $opencart_order     OpenCart order
     * @param       mixed           $order_id           Order ID from the request
     *
     * @throws      ResponseException
     */
    protected function assertOwnOrder($opencart_order, $order_id)
    {
        if (    empty($opencart_order)
            ||  !isset($opencart_order['payment_code'])
            ||  $opencart_order['payment_code'] !== 'payneteasy_form')
        {
            throw new ResponseException("Order with id '" . (int) $order_id . "' not found");
        }
    }

    /**
     * True, if the order is paid: it has the success status of this module
     *
     * @param       integer     $order_id       Order ID
     *
     * @return      boolean
     */
    public function isPaidOrder($order_id)
    {
        $this->load->model('checkout/order');

        $opencart_order = $this->model_checkout_order->getOrder($order_id);

        return  !empty($opencart_order)
            &&  $opencart_order['payment_code'] === 'payneteasy_form'
            &&  (int) $opencart_order['order_status_id'] === (int) $this->getModuleConfigValue('order_success_status');
    }

    /**
     * True, if the order has not got a payment result yet
     *
     * @param       array       $opencart_order     OpenCart order
     *
     * @return      boolean
     */
    protected function isAwaitingPayment(array $opencart_order)
    {
        // The order gets its first status only from the payment result
        return (int) $opencart_order['order_status_id'] === 0;
    }

    /**
     * Set order status to "payment success"
     *
     * @param       array       $opencart_order     OpenCart order
     */
    protected function completeOrder(array $opencart_order)
    {
        $order_id   = $opencart_order['order_id'];
        $status_id  = $this->getModuleConfigValue('order_success_status');

        if ((int) $opencart_order['order_status_id'] === 0)
        {
            $this->model_checkout_order->confirm($order_id, $status_id);
        }
        else
        {
            $this->model_checkout_order->update($order_id, $status_id);
        }
    }

    /**
     * Set order status to "payment failed"
     *
     * @param       array       $opencart_order     OpenCart order
     * @param       string      $message            Error message
     */
    protected function cancelOrder(array $opencart_order, $message)
    {
        $order_id   = $opencart_order['order_id'];
        $status_id  = $this->getModuleConfigValue('order_failure_status');

        if ((int) $opencart_order['order_status_id'] !== 0)
        {
            $this
                ->model_checkout_order
                ->update($order_id, $status_id, $message)
            ;

            return;
        }

        // The order is not confirmed yet and update() skips such orders.
        // confirm() is not used: it takes the products from stock and sends
        // the order mail. The status is set directly, the order becomes
        // visible to the merchant with the reason in its history.
        $this->db->query
        ("
            UPDATE `" . DB_PREFIX . "order`
            SET `order_status_id` = '" . (int) $status_id . "',
                `date_modified`   = NOW()
            WHERE `order_id` = '" . (int) $order_id . "'
              AND `order_status_id` = '0'
        ");

        if ($this->db->countAffected() > 0)
        {
            $this->addOrderNote($order_id, $status_id, $message);
        }
    }

    /**
     * Save PaynetEasy payment ids to database.
     * PaynetEasy id and client id will be saved.
     *
     * @param       Payment         $payment        PaynetEasy payment
     */
    protected function savePaymentIds(Payment $payment, $form_url = '', $amount = '', $currency = '')
    {
        $this->ensurePaymentsTable();

        $this->db->query
        ("
            INSERT INTO `" . DB_PREFIX . "payneteasy_form_payment`
            SET `paynet_id` = '{$this->db->escape($payment->getPaynetId())}',
                `client_id` = '{$this->db->escape($payment->getClientId())}',
                `created`   = '" . time() . "',
                `form_url`  = '{$this->db->escape(substr((string) $form_url, 0, 1024))}',
                `amount`    = '{$this->db->escape($amount)}',
                `currency`  = '{$this->db->escape(substr((string) $currency, 0, 3))}'
        ");
    }

    /**
     * Load PaynetEasy payment paynet_id from database.
     * The order may have several payment attempts: the one named
     * by the gateway is taken, if it belongs to this order.
     *
     * @param       Payment         $payment        PaynetEasy payment
     * @param       string          $paynet_id      PaynetEasy payment id from the gateway data
     *
     * @throws      RuntimeException                Can not found paynet_id for payment client_id
     */
    protected function loadPaymentIds(Payment $payment, $paynet_id)
    {
        $client_id = $payment->getClientId();

        $result = $this->db->query
        ("
            SELECT `paynet_id`
            FROM `" . DB_PREFIX . "payneteasy_form_payment`
            WHERE `client_id` = '{$this->db->escape($client_id)}'
              AND `paynet_id` = '{$this->db->escape($paynet_id)}'
        ");

        if ($paynet_id === '' || empty($result->row))
        {
            throw new RuntimeException("Can not find payment '" . (int) $paynet_id . "' for order '" . (int) $client_id . "'");
        }

        $payment->setPaynetId($result->row['paynet_id']);
    }

    /**
     * Get PaynetEasy payment transaction object by OpenCart order data array
     *
     * @param       MageOrder       $mageOrder          Magento order
     * @param       string          $redirectUrl        Url for final payment processing
     *
     * @return      PaymentTransaction                  PaynetEasy payment transaction
     */
    protected function getPaynetTransaction(array $opencart_order, $redirect_url = null)
    {
        $query_config        = new QueryConfig;
        $paynet_address      = new BillingAddress;
        $paynet_transaction  = new PaymentTransaction;
        $paynet_payment      = new Payment;
        $paynet_customer     = new Customer;

        // City and street up to 50 characters, postcode up to 10, the phone in the form
        // the gateway takes: the limits of the gateway. OpenCart keeps the data HTML-escaped.
        $paynet_address
            ->setCountry($opencart_order['payment_iso_code_2'])
            ->setCity(self::cut($opencart_order['payment_city'], 50))
            ->setFirstLine(self::cut($opencart_order['payment_address_1'], 50))
            ->setZipCode(self::cut($opencart_order['payment_postcode'], 10))
            ->setPhone(self::gatewayPhone($opencart_order['telephone']))
        ;

        // The gateway accepts only US and Canada state codes
        if (Validator::validateByRule($opencart_order['payment_zone_code'], Validator::STATE, false))
        {
            $paynet_address->setState($opencart_order['payment_zone_code']);
        }

        $paynet_customer
            ->setEmail($opencart_order['email'])
            ->setFirstName(self::cut($opencart_order['firstname'], 50))
            ->setLastName(self::cut($opencart_order['lastname'], 50))
            ->setIpAddress($opencart_order['ip'])
        ;

        $paynet_payment
            ->setClientId($opencart_order['order_id'])
            ->setDescription($this->getPaynetPaymentDescription($opencart_order))
            ->setAmount($this->getOrderAmount($opencart_order))
            ->setCurrency($opencart_order['currency_code'])
            ->setCustomer($paynet_customer)
            ->setBillingAddress($paynet_address)
        ;

        $query_config
            ->setEndPoint($this->getModuleConfigValue('end_point'))
            ->setLogin($this->getModuleConfigValue('login'))
            ->setSigningKey($this->getModuleConfigValue('signing_key'))
            ->setGatewayMode($this->getModuleConfigValue('gateway_mode'))
            ->setGatewayUrlSandbox($this->getModuleConfigValue('sandbox_gateway'))
            ->setGatewayUrlProduction($this->getModuleConfigValue('production_gateway'))
        ;

        if (Validator::validateByRule($redirect_url, Validator::URL, false))
        {
            $query_config
                ->setRedirectUrl($redirect_url)
                // The gateway notification has its own address and is answered without a redirect
                ->setCallbackUrl($redirect_url . (strpos($redirect_url, '?') === false ? '?' : '&') . 'callback=1')
            ;
        }

        $paynet_transaction
            ->setPayment($paynet_payment)
            ->setQueryConfig($query_config)
        ;

        return $paynet_transaction;
    }

    /**
     * The phone in the form the gateway takes (6-15 characters), or an empty string
     *
     * @param       string      $phone
     *
     * @return      string
     */
    public static function gatewayPhone($phone)
    {
        $phone  = trim(html_entity_decode((string) $phone, ENT_QUOTES, 'UTF-8'));
        $digits = preg_replace('/\D+/', '', $phone);
        $phone  = ($digits !== '' && strpos($phone, '+') === 0 ? '+' : '') . $digits;

        return strlen($phone) >= 6 && strlen($phone) <= 15 ? $phone : '';
    }

    /**
     * The text (HTML-escaped by OpenCart) as typed, cut to the given number of characters
     *
     * @param       string      $text
     * @param       integer     $length
     *
     * @return      string
     */
    public static function cut($text, $length)
    {
        $text = trim(html_entity_decode((string) $text, ENT_QUOTES, 'UTF-8'));

        return function_exists('mb_substr') ? mb_substr($text, 0, $length, 'UTF-8') : substr($text, 0, $length);
    }

    /**
     * Order total in the order currency.
     * OpenCart stores the total in the default currency.
     *
     * @param       array       $opencart_order     OpenCart order
     *
     * @return      string
     */
    protected function getOrderAmount(array $opencart_order)
    {
        // As many decimals as the currency has (none for JPY), but not more than two:
        // the request signature uses the amount multiplied by 100
        $decimals = min(2, max(0, (int) $this->currency->getDecimalPlace($opencart_order['currency_code'])));

        return number_format(
            (float) $this->currency->format(
                $opencart_order['total'],
                $opencart_order['currency_code'],
                $opencart_order['currency_value'],
                false
            ),
            $decimals, '.', ''
        );
    }

    /**
     * Get PaynetEasy order description by opencart order
     *
     * @param       array       $opencart_order     Magento order
     *
     * @return      string                          PaynetEasy order description
     */
    protected function getPaynetPaymentDescription(array $opencart_order)
    {
        $this->language->load('payment/payneteasy_form');

        return  "{$this->language->get('shopping_in')} {$this->getConfigValue('config_name')}; " .
                "{$this->language->get('order_id')}: {$opencart_order['order_id']}";
    }

    /**
     * Get PaymentProcessor with lazy load
     *
     * @return      PaymentProcessor
     */
    protected function getPaymentProcessor()
    {
        static $payment_processor = null;

        if (empty($payment_processor))
        {
            $payment_processor = new PaymentProcessor;

            // Short timeouts for the status request, which runs under the order lock
            $payment_processor->setGatewayClient(new PaynetEasyFormStatusTimeoutClient);
        }

        return $payment_processor;
    }

    /**
     * Get module config value
     *
     * @param       string      $key        Config value key
     *
     * @return      mixed                   Config value
     */
    protected function getModuleConfigValue($key)
    {
        // The settings are saved HTML-escaped by OpenCart: the gateway gets them as typed
        $value = $this->getConfigValue("payneteasy_form_{$key}");

        return is_string($value) ? html_entity_decode($value, ENT_QUOTES, 'UTF-8') : $value;
    }

    /**
     * Get any config value
     *
     * @param       string      $key        Config value key
     *
     * @return      mixed                   Config value
     */
    protected function getConfigValue($key)
    {
        return $this->config->get($key);
    }
}

/**
 * Gateway client with short timeouts for the status request.
 *
 * The status request runs under the order lock, and a second request waits for that lock only
 * 15 seconds. With the library timeouts (10 + 60 seconds) a slow gateway keeps the lock long
 * enough for a parallel notification to get 503. A status answer slower than 10 seconds is a
 * temporary failure here: the status request only reads, and the notification or the customer
 * return repeats it.
 *
 * Other requests (sale-form) keep the library timeouts: a shorter timeout there would lose
 * the answer to a payment that may have been created.
 */
class PaynetEasyFormStatusTimeoutClient extends \PaynetEasy\PaynetEasyApi\Transport\GatewayClient
{
    /**
     * Connection timeout of the status request, seconds
     */
    const STATUS_CONNECT_TIMEOUT = 5;

    /**
     * Total timeout of the status request, seconds
     */
    const STATUS_TIMEOUT = 10;

    /**
     * {@inheritdoc}
     */
    protected function sendRequest(\PaynetEasy\PaynetEasyApi\Transport\Request $request)
    {
        if ($request->getApiMethod() !== 'status')
        {
            return parent::sendRequest($request);
        }

        $options = $this->curlOptions;

        $this->curlOptions[CURLOPT_CONNECTTIMEOUT] = self::STATUS_CONNECT_TIMEOUT;
        $this->curlOptions[CURLOPT_TIMEOUT]        = self::STATUS_TIMEOUT;

        try
        {
            return parent::sendRequest($request);
        }
        finally
        {
            $this->curlOptions = $options;
        }
    }
}
