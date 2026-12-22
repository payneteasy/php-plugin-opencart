<?php

class ControllerPaymentPaynetEasyForm extends Controller
{
    /**
     * Times the page of a payment that is not finished opens itself again, every
     * WAIT_SECONDS seconds; then the customer sees that the result is not known yet
     */
    const MAX_WAIT_PAGES = 12;

    const WAIT_SECONDS = 10;

    /**
     * Display "Continue" button on checkout form
     */
    public function index()
    {
        $this->language->load('payment/payneteasy_form');

        $this->data['button_continue']          = $this->language->get('button_continue');
        $this->data['button_continue_action']   = $this->getSecureLink('payment/payneteasy_form/start');

        $this->template = $this->getTemplatePath('payneteasy_form_checkout.php');

        $this->render();
    }

    /**
     * Start order processing and redirect to PaynetEasy
     */
    public function start()
    {
        if (!$this->canStart())
        {
            $this->redirect($this->getSecureLink('checkout/cart'));
        }

        $this->language->load('payment/payneteasy_form');
        $this->load->model('payment/payneteasy_form');

        $order_id       = $this->session->data['order_id'];
        $redirect_url   = $this->getSecureLink('payment/payneteasy_form/finish', "order_id={$order_id}", 'SSL');

        try
        {
            // The form of a payment started for this order a few minutes ago, or a new one
            $form_url = $this
                ->model_payment_payneteasy_form
                ->startSale($order_id, $redirect_url)
            ;
        }
        catch (\Throwable $exception)
        {
            $this->logException($exception);

            // The order has a result, a payment that can not be checked now, or a start of
            // another request: the customer must not pay again for an order that may be paid
            if (    $exception instanceof \PaynetEasy\PaynetEasyApi\Exception\ResponseException
                || ($exception instanceof RuntimeException && $exception->getCode() === ModelPaymentPayneteasyForm::LOCK_BUSY))
            {
                switch ($this->model_payment_payneteasy_form->getStartRefusalKind($order_id))
                {
                    case 'paid':
                        $this->successRedirect();
                    case 'failed':
                    case 'missing':
                        // Nothing to pay here (also a start that failed and cancelled the order)
                        $this->errorRedirect('text_technical_error');
                }

                $this->messagePage('text_payment_processing_title', 'text_result_unknown');
                return;
            }

            // The customer data did not pass the checks of the gateway (phone, address); settings
            // of the module that do not allow a payment get the neutral text
            $this->errorRedirect($exception instanceof \PaynetEasy\PaynetEasyApi\Exception\ValidationException
                                 && $exception->getCode() === ModelPaymentPayneteasyForm::DATA_ERROR
                                 ? 'text_data_error' : 'text_technical_error');
        }

        $this->redirect($form_url);
    }

    /**
     * Receive PaynetEasy callback data, finish order processing
     * and redirect to page with payment result
     */
    public function finish()
    {
        $this->language->load('payment/payneteasy_form');
        $this->load->model('payment/payneteasy_form');

        $order_id = isset($this->request->get['order_id']) ? (int) $this->request->get['order_id'] : 0;
        // Request parameters of the URL and the form: cookies are not callback data.
        // Only the scalar gateway fields go to the library.
        $callback = array();
        foreach (array_merge($_GET, $_POST) as $field => $value)
        {
            if (is_string($field) && is_scalar($value) && preg_match('/^[a-z_-]{1,40}$/', $field))
            {
                $callback[$field] = (string) $value;
            }
        }
        // The gateway's server notification: answered with a short text, never redirected
        $is_server_callback = isset($_GET['callback']) && $_GET['callback'] === '1';

        // The gateway returns the customer with a cross-site POST, which carries no SameSite=Lax
        // shop cookie: the shop would start a new session and the customer would lose the login
        // and the cart. The request is re-issued as a GET of the same site, and the new session
        // cookie of this request is not sent. Only the fields that are checked go to the query.
        // Only a browser is redirected: a notification of the gateway server to an address
        // without callback=1 (a payment started by an old version) is processed at once.
        // A browser says so with Sec-Fetch-Mode, older ones with their User-Agent.
        $is_browser = isset($_SERVER['HTTP_SEC_FETCH_MODE'])
                    ? $_SERVER['HTTP_SEC_FETCH_MODE'] === 'navigate'
                    : (isset($_SERVER['HTTP_USER_AGENT']) && stripos($_SERVER['HTTP_USER_AGENT'], 'Mozilla') === 0);

        if (!$is_server_callback && $is_browser && isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_POST))
        {
            $fields = array();
            $posted = array_merge($_GET, $_POST);
            foreach (array('order_id', 'status', 'orderid', 'paynet-order-id', 'client_orderid', 'merchant_order',
                           'merchant-order-id', 'control', 'merchant_control', 'amount') as $field)
            {
                if (isset($posted[$field]) && is_scalar($posted[$field]))
                {
                    $fields[$field] = substr((string) $posted[$field], 0, 255);
                }
            }

            header_remove('Set-Cookie');
            // The address carries the signed fields: it is not kept or passed on
            header('Cache-Control: no-store');
            header('Referrer-Policy: no-referrer');
            if (session_status() === PHP_SESSION_ACTIVE)
            {
                session_abort();
            }

            $target = $this->getSecureLink('payment/payneteasy_form/finish');
            header('Location: ' . $target . (strpos($target, '?') === false ? '?' : '&') . http_build_query($fields, '', '&'), true, 303);
            exit;
        }

        // The notification of a payment started by an old version comes without callback=1:
        // a request that is not from a browser is answered like a notification
        if (!$is_server_callback && !$is_browser)
        {
            $is_server_callback = true;
        }

        // A notification that ends before it is answered (the database layer of older PHP versions
        // stops the request on an error) is repeated by the gateway: the answer is 503 until the
        // result is known
        if ($is_server_callback && !headers_sent())
        {
            http_response_code(503);
            header('Retry-After: 60');
        }

        // A request with the signature of the gateway: a failure to process it now is
        // temporary and the result may still come
        $is_signed = $this->model_payment_payneteasy_form->isSignedRequest($order_id, $callback);

        try
        {
            $response = $this
                ->model_payment_payneteasy_form
                ->finishSale($order_id, $callback, !$is_server_callback)
            ;
        }
        catch (\Throwable $exception)
        {
            $this->logException($exception);

            $temporary = $is_signed && $this->model_payment_payneteasy_form->isTemporaryFailure($exception);

            // The gateway repeats the notification that the shop could not process now
            if ($is_server_callback)
            {
                $this->answerServerCallback($temporary ? 503 : 400);
            }

            // The payment may exist: the customer waits for the result, a new payment is not offered
            if ($temporary)
            {
                $this->waitPage($order_id, $callback);
                return;
            }

            $this->resultUnknownPage($order_id, $is_signed);
            return;
        }

        if ($is_server_callback)
        {
            // Processed: also a notification that the payment is still processing (the order waits,
            // the gateway sends the final result in its own notification)
            $this->answerServerCallback(200);
        }

        // The customer came back before the payment was finished
        if ($response !== null && $response->isProcessing())
        {
            $this->waitPage($order_id, $callback);
            return;
        }

        // The order already has a payment result (repeated return or callback):
        // the result is taken from the order, the customer of this order
        // goes to the result page, anybody else to the home page
        if ($response === null)
        {
            $own_order = isset($this->session->data['order_id'])
                      && (int) $this->session->data['order_id'] === $order_id;

            if (!$own_order)
            {
                $this->redirect($this->getSecureLink('common/home'));
            }
            elseif ($this->model_payment_payneteasy_form->isPaidOrder($order_id))
            {
                $this->successRedirect();
            }
            elseif ($this->model_payment_payneteasy_form->hasLateApproval($order_id))
            {
                // A payment was approved after the order got its result: the shop checks it
                $this->resultUnknownPage($order_id, false);
                return;
            }
            else
            {
                $this->errorRedirect('text_payment_not_passed');
            }
        }
        elseif ($response->isApproved())
        {
            $this->successRedirect();
        }
        else
        {
            $this->log->write("PaynetEasy: payment of order {$order_id} is not approved, status '" .
                              preg_replace('/[^a-z_-]/i', '', (string) $response->getStatus()) . "'");

            // Another payment of the order is still open (the order waits for it) or has paid it
            // meanwhile: no new payment is offered
            switch ($this->model_payment_payneteasy_form->getStartRefusalKind($order_id))
            {
                case 'paid':
                    $this->successRedirect();
                case 'unknown':
                    $this->resultUnknownPage($order_id, false);
                    return;
            }

            if ($this->model_payment_payneteasy_form->hasLateApproval($order_id))
            {
                $this->resultUnknownPage($order_id, false);
                return;
            }

            $this->errorRedirect('text_payment_not_passed');
        }
    }

    /**
     * Answers the gateway's server notification and ends the request
     *
     * @param       integer     $code       200: processed, 503: send it again, 400: not accepted
     */
    protected function answerServerCallback($code)
    {
        $lines = array(200 => 'HTTP/1.1 200 OK', 503 => 'HTTP/1.1 503 Service Unavailable', 400 => 'HTTP/1.1 400 Bad Request');
        $code  = isset($lines[$code]) ? $code : 400;

        if (!headers_sent())
        {
            header($lines[$code]);
            http_response_code($code);
            header('Content-Type: text/plain; charset=UTF-8');
            if ($code === 503)
            {
                header('Retry-After: 60');
            }
            else
            {
                header_remove('Retry-After');
            }
        }

        echo $code === 200 ? 'OK' : ($code === 503 ? 'RETRY' : 'ERROR');
        exit;
    }

    /**
     * The page of a payment that is not finished: it opens itself again a few times and
     * then says that the result is not known yet
     *
     * @param       integer     $order_id       Order ID
     * @param       array       $callback       Signed fields of the return
     */
    protected function waitPage($order_id, array $callback)
    {
        $shown = isset($this->request->get['pne_wait']) ? max(0, (int) $this->request->get['pne_wait']) : 0;

        if ($shown >= self::MAX_WAIT_PAGES)
        {
            $this->resultUnknownPage($order_id, true);
            return;
        }

        // The same signed fields: the order may get its result from the gateway notification
        $fields = array('order_id' => (int) $order_id);
        foreach (array('status', 'orderid', 'paynet-order-id', 'client_orderid', 'merchant_order',
                       'merchant-order-id', 'control', 'merchant_control', 'amount') as $field)
        {
            if (isset($callback[$field]))
            {
                $fields[$field] = substr($callback[$field], 0, 255);
            }
        }
        $fields['pne_wait'] = $shown + 1;

        $target = $this->getSecureLink('payment/payneteasy_form/finish');
        header('Cache-Control: no-store');
        header('Referrer-Policy: no-referrer');
        header('Refresh: ' . self::WAIT_SECONDS . '; url=' . $target . (strpos($target, '?') === false ? '?' : '&') . http_build_query($fields, '', '&'));

        $this->messagePage('text_payment_processing_title', 'text_payment_processing');
    }

    /**
     * The page of a payment with a result that is not known: the order is not changed,
     * the merchant gets a note when the request was signed by the gateway
     *
     * @param       integer     $order_id       Order ID
     * @param       boolean     $signed         The request has the signature of the gateway
     */
    protected function resultUnknownPage($order_id, $signed)
    {
        $own_order = isset($this->session->data['order_id'])
                  && (int) $this->session->data['order_id'] === (int) $order_id;

        // Nobody waits for the result of another order
        if (!$own_order && !$signed)
        {
            $this->redirect($this->getSecureLink('common/home'));
        }

        if ($signed)
        {
            $this->model_payment_payneteasy_form->noteUnknownResult($order_id);
        }

        header('Cache-Control: no-store');
        header('Referrer-Policy: no-referrer');

        $this->messagePage('text_payment_processing_title', 'text_result_unknown');
    }

    /**
     * A page of the shop with one of the fixed texts
     *
     * @param       string      $title_key      Language key of the heading
     * @param       string      $text_key       Language key of the text
     */
    protected function messagePage($title_key, $text_key)
    {
        $this->document->setTitle($this->language->get($title_key));

        $this->data['heading_title']            = $this->language->get('heading_title');
        $this->data['text_payment_failed']      = $this->language->get($title_key);
        $this->data['text_payment_fail_reason'] = $this->language->get($text_key);

        $this->data['button_continue']          = $this->language->get('button_continue');
        $this->data['continue']                 = $this->getSecureLink('common/home');

        // No link to the page of a failed payment: the result is not known
        $this->setTemplateBreadcrumb('text_home', 'common/home', false);

        $this->template = $this->getTemplatePath('payneteasy_form_error.php');

        $this->children = array
        (
            'common/column_left',
            'common/column_right',
            'common/content_top',
            'common/content_bottom',
            'common/footer',
            'common/header'
        );

        $this->response->setOutput($this->render());
    }

    /**
     * Display page with error message if payment failed
     */
    public function error()
    {
        $this->language->load('payment/payneteasy_form');
        $this->document->setTitle($this->language->get('error_heading_title'));

        $this->data['heading_title']            = $this->language->get('heading_title');
        $this->data['text_payment_failed']      = $this->language->get('text_payment_failed');
        $this->data['text_payment_fail_reason'] = isset($this->session->data['payment_fail_reason'])
                                                ? $this->session->data['payment_fail_reason']
                                                : $this->language->get('text_payment_not_passed');

        $this->data['button_continue']          = $this->language->get('button_continue');
        $this->data['continue']                 = $this->getSecureLink('checkout/checkout');

        $this->setErrorBreadcrumbs();

        $this->template = $this->getTemplatePath('payneteasy_form_error.php');

        $this->children = array
        (
            'common/column_left',
            'common/column_right',
            'common/content_top',
            'common/content_bottom',
            'common/footer',
            'common/header'
        );

        $this->response->setOutput($this->render());
    }

    /**
     * Redirect to page with success message
     */
    protected function successRedirect()
    {
        $this->redirect($this->getSecureLink('checkout/success'));
    }

    /**
     * Redirect to page with error message
     *
     * @param       string      $message_key        Error message language key
     */
    protected function errorRedirect($message_key)
    {
        $this->session->data['payment_fail_reason'] = $this->language->get($message_key);
        $this->redirect($this->getSecureLink('payment/payneteasy_form/error'));
    }

    /**
     * Get template path for continue button on checkout form
     *
     * @return      string      Template path
     */
    protected function getTemplatePath($template_name)
    {
        $custom_path = "{$this->config->get('config_template')}/template/payment/{$template_name}";

        if (file_exists(DIR_TEMPLATE . $custom_path))
        {
            return $custom_path;
        }
        else
        {
            return "default/template/payment/{$template_name}";
        }
    }

    /**
     * True, if context valid for start payment, false otherwise
     *
     * @return      boolean
     */
    protected function canStart()
    {
        if (    (!$this->cart->hasProducts() &&  empty($this->session->data['vouchers']))
            ||  (!$this->cart->hasStock()    && !$this->config->get('config_stock_checkout')))
        {
            return false;
        }

        // If the customer is not logged in
        // and guest checkout disabled
        // or login is required before price
        // or order has downloads
        if (    !$this->customer->isLogged()
            && (   !$this->config->get('config_guest_checkout')
                ||  $this->config->get('config_customer_price')
                ||  $this->cart->hasDownload()
                ||  $this->cart->hasRecurringProducts())
           )
        {
            return false;
        }

        return true;
    }

    /**
     * Set breadcrumbs for error page
     */
    protected function setErrorBreadcrumbs()
    {
        $this->language->load('checkout/checkout');

        $this->setTemplateBreadcrumb('text_home',     'common/home', false);
        $this->setTemplateBreadcrumb('text_cart',     'checkout/cart');
        $this->setTemplateBreadcrumb('heading_title', 'checkout/checkout');

        $this->language->load('payment/payneteasy_form');

        $this->setTemplateBreadcrumb('error_heading_title', 'payment/payneteasy_form/error');
    }

    /**
     * Set template breadcrubm
     *
     * @param       string      $phrase_key         Breadcrumb phrase key
     * @param       string      $route              Breadcrumb route
     * @param       boolean     $add_separator      Add breadcrumbs separator or not
     */
    protected function setTemplateBreadcrumb($phrase_key, $route, $add_separator = true)
    {
        if (!isset($this->data['breadcrumbs']) || !is_array($this->data['breadcrumbs']))
        {
            $this->data['breadcrumbs'] = array();
        }

   		$this->data['breadcrumbs'][] = array
        (
       		'text'      => $this->language->get($phrase_key),
			'href'      => $this->getSecureLink($route),
      		'separator' => $add_separator ? $this->language->get('text_separator') : false
   		);
    }

    /**
     * Log exception
     *
     * @param       \Throwable      $exception      Exception to log
     */
    protected function logException(\Throwable $exception)
    {
        // Short facts only: no stack trace with request data
        $this->log->write('PaynetEasy: ' . get_class($exception) . ': ' . $exception->getMessage());
    }

    /**
     * Get secure (with https) link
     *
     * @param       string      $route      Route
     * @param       string      $params     Route parameters
     *
     * @return      string                  URL
     */
    protected function getSecureLink($route, $params = '')
    {
        return str_replace('&amp;', '&', $this->url->link($route, $params, 'SSL'));
    }
}