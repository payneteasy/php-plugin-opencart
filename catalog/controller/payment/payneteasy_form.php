<?php

class ControllerPaymentPaynetEasyForm extends Controller
{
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
        catch (Exception $exception)
        {
            $this->logException($exception);
            // The customer data did not pass the checks of the gateway (phone, address)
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

        try
        {
            $response = $this
                ->model_payment_payneteasy_form
                ->finishSale($order_id, $callback)
            ;
        }
        catch (Exception $exception)
        {
            $this->logException($exception);

            if ($is_server_callback)
            {
                $this->answerServerCallback(false);
            }

            $this->errorRedirect('text_technical_error');
        }

        if ($is_server_callback)
        {
            $this->answerServerCallback(true);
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
            $this->errorRedirect('text_payment_not_passed');
        }
    }

    /**
     * Answers the gateway's server notification and ends the request
     *
     * @param       bool        $ok         The notification was processed
     */
    protected function answerServerCallback($ok)
    {
        if (!headers_sent())
        {
            header($ok ? 'HTTP/1.1 200 OK' : 'HTTP/1.1 400 Bad Request');
            header('Content-Type: text/plain; charset=UTF-8');
        }

        echo $ok ? 'OK' : 'ERROR';
        exit;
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
     * @param       strign      $message_key        Error message language key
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
     * @param       Exception       $exception      Exception to log
     */
    protected function logException(Exception $exception)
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