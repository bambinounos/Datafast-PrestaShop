<?php

use Monolog\Handler\StreamHandler;
use Monolog\Logger;  
use PrestaShop\PrestaShop\Core\Payment\PaymentOption;
use datafast\payment\model\Amount;
use datafast\payment\model\Constants;
use datafast\payment\model\CustomerInfo;
use datafast\payment\model\CartInfo;
use datafast\payment\model\DatafastRequest;
use datafast\payment\model\ProductInfo;
use datafast\payment\PaymentService;
use datafast\payment\PayerNormalizer;
use datafast\payment\datafast\payment\Config; 
use datafast\payment\datafast\payment\model\Message;
use datafast\payment\datafast\payment\model\Payment;
use datafast\payment\model\Environment;
use datafast\payment\model\DatafastCardWallet;
use datafast\payment\model\DatafastPaymentLink;

include_once __DIR__ . '/src/classes/datafast/payment/model/Constants.php';
include_once __DIR__ . '/src/classes/datafast/payment/model/Environment.php';
include_once __DIR__ . '/src/classes/datafast/payment/model/Amount.php';
include_once __DIR__ . '/src/classes/datafast/payment/model/CardBrands.php';
include_once __DIR__ . '/src/classes/datafast/payment/model/Message.php';
include_once __DIR__ . '/src/classes/datafast/payment/model/Payment.php';
include_once __DIR__ . '/src/classes/datafast/payment/model/ProductInfo.php';
include_once __DIR__ . '/src/classes/datafast/payment/model/CartInfo.php';
include_once __DIR__ . '/src/classes/datafast/payment/model/CustomerInfo.php';
include_once __DIR__ . '/src/classes/datafast/payment/model/DatafastRequest.php';
include_once __DIR__ . '/src/classes/datafast/payment/model/DatafastCardWallet.php';
include_once __DIR__ . '/src/classes/datafast/payment/model/DatafastPaymentLink.php';
include_once __DIR__ . '/src/classes/datafast/payment/model/DatafastInstallments.php';
include_once __DIR__ . '/src/classes/datafast/payment/PayerNormalizer.php';
include_once __DIR__ . '/src/classes/datafast/payment/PaymentService.php';
include_once __DIR__ . '/src/classes/datafast/payment/datafastDB.php';
include_once __DIR__ . '/src/classes/datafast/payment/Config.php';


if (!defined('_PS_VERSION_')) {
    exit;
}

class datafast extends PaymentModule
{

    private $_html = '';
    private $status_module;


    public function __construct()
    {
        $this->name = 'datafast';
        $this->tab = 'payments_gateways';
        $this->version = '2.8.0';
        $this->author = 'Datafast';
        $this->need_instance = 0;
        $this->is_configurable = 1;
        $this->controllers = ['result', 'error', 'ajaxcall', 'ajaxcheckout', 'ajaxtest', 'paylink', 'paylinkresult', 'paylinkapi'];

        $this->ps_versions_compliancy = ['min' => '1.7.6.0', 'max' => _PS_VERSION_];

        $this->bootstrap = true;
        parent::__construct();

        $this->displayName = $this->trans('Botón de Datafast', [], 'Modules.Datafast.Admin');
        $this->description = $this->trans('Módulo de pagos de Datafast', [], 'Modules.Datafast.Admin');
        $this->confirmUninstall = $this->trans('Está seguro que desea desinstalar el módulo de pagos de Datafast?', [], 'Modules.Datafast.Admin');

        $this->checkIfConfigurationIsProvided();
        if ($this->id && $this->active) {
            $this->checkForCurrency();
        }
    }

    /**
     * Ensure module is properly registered in all PS9-required tables:
     * - ps_module_shop (required for Hook::exec INNER JOIN)
     * - ps_hook_module (hook registrations per shop)
     * - ps_module_country (required for payment modules)
     * - ps_module_currency (required for payment modules)
     */
    private function ensureHooksRegistered(): void
    {
        $shopId = (int) $this->context->shop->id;
        $moduleId = (int) $this->id;

        // 1. Ensure ps_module_shop entry exists (CRITICAL for PS9 hook dispatch)
        $existsInShop = (bool) Db::getInstance()->getValue(
            'SELECT id_module FROM `' . _DB_PREFIX_ . 'module_shop` WHERE id_module = ' . $moduleId . ' AND id_shop = ' . $shopId
        );
        if (!$existsInShop) {
            Db::getInstance()->insert('module_shop', [
                'id_module' => $moduleId,
                'id_shop' => $shopId,
            ]);
            PrestaShopLogger::addLog('[Datafast] Insertado en ps_module_shop para shop=' . $shopId, 2);
        }

        // 2. Ensure hooks are registered
        $requiredHooks = ['paymentOptions', 'paymentReturn', 'displayHeader', 'actionOrderStatusUpdate'];
        foreach ($requiredHooks as $hook) {
            try {
                if (!$this->isRegisteredInHook($hook)) {
                    $this->registerHook($hook);
                }
            } catch (\Throwable $e) {
                // Hook already exists in DB for another shop context - safe to ignore
            }
        }

        // 3. Ensure ps_module_country entries (required for payment hooks in PS9)
        $countryCount = (int) Db::getInstance()->getValue(
            'SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'module_country` WHERE id_module = ' . $moduleId . ' AND id_shop = ' . $shopId
        );
        if ($countryCount === 0) {
            $countries = Country::getCountries($this->context->language->id, true);
            foreach ($countries as $country) {
                Db::getInstance()->insert('module_country', [
                    'id_module' => $moduleId,
                    'id_shop' => $shopId,
                    'id_country' => (int) $country['id_country'],
                ], false, true, Db::INSERT_IGNORE);
            }
            PrestaShopLogger::addLog('[Datafast] Insertados ' . count($countries) . ' países en ps_module_country', 2);
        }

        // 4. Ensure ps_module_currency entries (required for payment hooks in PS9)
        $currencyCount = (int) Db::getInstance()->getValue(
            'SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'module_currency` WHERE id_module = ' . $moduleId . ' AND id_shop = ' . $shopId
        );
        if ($currencyCount === 0) {
            $currencies = Currency::getCurrencies(false, true);
            foreach ($currencies as $currency) {
                Db::getInstance()->insert('module_currency', [
                    'id_module' => $moduleId,
                    'id_shop' => $shopId,
                    'id_currency' => (int) $currency['id_currency'],
                ], false, true, Db::INSERT_IGNORE);
            }
            PrestaShopLogger::addLog('[Datafast] Insertadas ' . count($currencies) . ' monedas en ps_module_currency', 2);
        }
    }

    public function checkIfConfigurationIsProvided(): void
    {
        $requiredKeys = [
            'DATAFAST_DEV',
            'DATAFAST_PRODULR',
            'DATAFAST_ENTITY_ID',
            'DATAFAST_BEARER_TOKEN',
            'DATAFAST_MID',
            'DATAFAST_TID',
            'DATAFAST_RISK',
            'DATAFAST_PROVEEDOR',
            'DATAFAST_PREFIJOTRX',
        ];

        foreach ($requiredKeys as $key) {
            $value = Configuration::get($key, null);
            if (empty($value)) {
                $this->warning = 'Toda la información debe ser configurada antes de utilizar el módulo.';
                $this->status_module = false;
                return;
            }
        }
    }

    public function checkForCurrency(): void
    {
        $currencies = Currency::checkPaymentCurrencies($this->id);
        if (!is_array($currencies) || !count($currencies)) {
            $this->warning = $this->l('No currency has been set for this module.');
        }
    }

    public function checkForLogsFolder(): void
    {
        $logFolder = Constants::LOGGER_FOLDER;
        if (!file_exists($logFolder)) {
            mkdir($logFolder, 0777, true);
        }
    }

    public function install()
    {
        if (extension_loaded('curl') == false) {
            $this->_errors[] = $this->l('You have to enable the cURL extension on your server to install this module');
            return false;
        }
        Configuration::updateValue('DATAFAST_VERSION', $this->version);
        Configuration::updateValue('DATAFAST_DEV', true);

        // Defaults para Links de Pago (cobro sin datáfono / sin registro del cliente)
        if (Configuration::get('DATAFAST_PAYLINK_EXPIRY_DAYS') === false) {
            Configuration::updateValue('DATAFAST_PAYLINK_EXPIRY_DAYS', 7);
        }
        if (Configuration::get('DATAFAST_PAYLINK_IVA_RATE') === false) {
            Configuration::updateValue('DATAFAST_PAYLINK_IVA_RATE', 0.15);
        }
        if (Configuration::get('DATAFAST_PAYLINK_CREATE_ORDER') === false) {
            Configuration::updateValue('DATAFAST_PAYLINK_CREATE_ORDER', 1);
        }

        PrestaShopLogger::addLog('Instalación de módulo de pagos de Datafast', 2);


        if (!$this->createTableDatafast()) {
            $this->_errors[] = $this->l('No se pudo crear la base de datos para el módulo de Datafast');
            return false;
        }else{
            Db::getInstance()->execute('ALTER TABLE '._DB_PREFIX_.'datafast_transactions MODIFY COLUMN `request_json` TEXT DEFAULT NULL');
            Db::getInstance()->execute('ALTER TABLE '._DB_PREFIX_.'datafast_transactions MODIFY COLUMN `response_json` TEXT DEFAULT NULL');
            Db::getInstance()->execute('ALTER TABLE '._DB_PREFIX_.'datafast_transactions MODIFY COLUMN `customer_id` VARCHAR (100) DEFAULT NULL');
            Db::getInstance()->execute('ALTER TABLE '._DB_PREFIX_.'datafast_customertoken MODIFY COLUMN `customer_id` VARCHAR (100) DEFAULT NULL');
        }
        
        if (!$this->createTableInstallments()) {
            $this->_errors[] = $this->l('No se pudo crear la tabla para almacenar la configuración de tipos de creditos para el módulo de Datafast');
            return false;
        } 

		if (!$this->createTableTermType()) {
            $this->_errors[] = $this->l('No se pudo crear la tabla de tipos de creditos para el módulo de Datafast');
            return false;
        }
         
            $this->insertDataTermType();
        



        if (!$this->createTableCustomerToken()) {
            $this->_errors[] = $this->l('No se pudo crear la tabla de tokenizacion de clientes para el módulo de Datafast');
            return false;
        }

        if (!$this->createTablePaymentLinks()) {
            $this->_errors[] = $this->l('No se pudo crear la tabla de links de pago para el módulo de Datafast');
            return false;
        }

        DatafastCardWallet::ensureSchema();
        DatafastPaymentLink::ensureSchemaColumns();


        if (parent::install()
            && $this->registerHook('paymentOptions')
            && $this->registerHook('paymentReturn')
            && $this->registerHook('displayHeader')
			&& $this->registerHook('actionOrderStatusUpdate'))

			{
            

            $this->addOrderState($this->l('Reembolso - Datafast'));

            return true;
        } else {
            $this->_errors[] = $this->l('No se pudo registrar los payments hooks en el botón de Datafast');
            return false;
        }
    }

    public function addOrderState($name)
    {
        $state_exist = false;
        $states = OrderState::getOrderStates((int)$this->context->language->id);
 
        // check if order state exist
        foreach ($states as $state) {
            if (in_array($name, $state)) {
                $state_exist = true;
                break;
            }
        }
 

        if (!$state_exist) {
            $order_state = new OrderState();
            $order_state->color = '#00ac72';
            $order_state->send_email = true;
            $order_state->module_name = 'Datafast';
            $order_state->template = 'Datafast';
            $order_state->name = array();
            $languages = Language::getLanguages(false);
            foreach ($languages as $language)
                $order_state->name[ $language['id_lang'] ] = $name;

            $order_state->add();
        }
 
        return true;
    }


    public function createTableDatafast()
    {
        return Db::getInstance()->execute(
            'CREATE TABLE IF NOT EXISTS ' . _DB_PREFIX_ . 'datafast_transactions(
            `id` INTEGER(11) NOT NULL PRIMARY KEY AUTO_INCREMENT,
            `cart_id` INTEGER(11) DEFAULT NULL,
            `customer_id` VARCHAR (100) DEFAULT NULL,          
            `checkout_id` VARCHAR (100) DEFAULT NULL,
            `result_description` TEXT DEFAULT NULL,
            `transaction_id` VARCHAR (100) DEFAULT NULL,
            `payment_type` VARCHAR (100) DEFAULT NULL,
            `payment_brand` VARCHAR (100) DEFAULT NULL,
            `amount` FLOAT(11) DEFAULT NULL,
            `merchant_transactionId` VARCHAR (100) DEFAULT NULL,
            `result_code` VARCHAR (100) DEFAULT NULL,
            `extended_description` TEXT DEFAULT NULL,
            `acquirer_response` VARCHAR (64) DEFAULT NULL,
            `auth_code` VARCHAR (64) DEFAULT NULL,
            `response` VARCHAR (64) DEFAULT NULL,
            `acquirer_code` VARCHAR (64) DEFAULT NULL,
            `batch_no` VARCHAR (64) DEFAULT NULL,
            `interest` FLOAT(11) DEFAULT NULL,
            `total_amount` FLOAT(11) DEFAULT NULL,
            `reference_no` VARCHAR (64) DEFAULT NULL,
            `bin` VARCHAR (20) DEFAULT NULL,
            `last_4_Digits` VARCHAR (4) DEFAULT NULL,
            `email` VARCHAR (200) DEFAULT NULL,
            `shopper_mid` VARCHAR (200) DEFAULT NULL,
            `shopper_tid` VARCHAR (200) DEFAULT NULL,
            `timestamp` VARCHAR (200) DEFAULT NULL,
            `request_json` TEXT DEFAULT NULL,
            `response_json` TEXT DEFAULT NULL,
            `status` TINYINT DEFAULT NULL,
            `updated_at` DATETIME DEFAULT NULL)
            ENGINE = ' . _MYSQL_ENGINE_ . ' '
        );
    }
 
	public function createTableInstallments()
    {
        return Db::getInstance()->execute(
            'CREATE TABLE IF NOT EXISTS ' . _DB_PREFIX_ . 'datafast_installments (
            `id_installment` INTEGER(11) NOT NULL PRIMARY KEY AUTO_INCREMENT,
            `name` VARCHAR (200) ,
            `id_termtype` INTEGER(11) DEFAULT NULL,
            `installments` INTEGER(11) DEFAULT NULL,
            `active` TINYINT,
            `deleted` TINYINT,
            `updated_at` DATETIME DEFAULT NULL)
            ENGINE = ' . _MYSQL_ENGINE_ . ' '
        );
    }


	public function createTableTermType()
    {
        return Db::getInstance()->execute(
            'CREATE TABLE IF NOT EXISTS ' . _DB_PREFIX_ . 'datafast_termtype (
            `id` INTEGER(11) NOT NULL PRIMARY KEY AUTO_INCREMENT,
            `name` VARCHAR (200) ,
			`code` VARCHAR (100) ,
            `active` TINYINT)
            ENGINE = ' . _MYSQL_ENGINE_ . ' '
        );
    }

	public function insertDataTermType()
    {
       
            $query00 =  " INSERT INTO " . _DB_PREFIX_ . "datafast_termtype(name,code,active) ".
                        " SELECT 'Corriente','00',1 FROM (SELECT 1) t ".
                        " WHERE NOT EXISTS (SELECT code FROM  " . _DB_PREFIX_ . "datafast_termtype ".
                        " WHERE code='00')";
            Db::getInstance()->execute($query00);
			 
            $query01 = " INSERT INTO " . _DB_PREFIX_ . "datafast_termtype(name,code,active) ".
						" SELECT 'Diferido corriente','01',1 FROM (SELECT 1) t".
						" WHERE NOT EXISTS (SELECT code FROM  " . _DB_PREFIX_ . "datafast_termtype ".
						" WHERE code='01')";
            Db::getInstance()->execute($query01);

            $query02 = " INSERT INTO " . _DB_PREFIX_ . "datafast_termtype(name,code,active) ".
						" SELECT 'Diferido con Interés','02',1 FROM (SELECT 1) t ".
						" WHERE NOT EXISTS (SELECT code FROM  " . _DB_PREFIX_ . "datafast_termtype ".
						" WHERE code='02')";
            Db::getInstance()->execute($query02);

            $query03 = " INSERT INTO " . _DB_PREFIX_ . "datafast_termtype(name,code,active) ".
						" SELECT 'Diferido sin Interés','03',1 FROM (SELECT 1) t".
						" WHERE NOT EXISTS (SELECT code FROM  " . _DB_PREFIX_ . "datafast_termtype ".
						" WHERE code='03')";
            Db::getInstance()->execute($query03);

            $query07 = " INSERT INTO " . _DB_PREFIX_ . "datafast_termtype(name,code,active) ".
						" SELECT 'Diferido con Interés + Meses de Gracia','07',1 FROM (SELECT 1) t".
						" WHERE NOT EXISTS (SELECT code FROM  " . _DB_PREFIX_ . "datafast_termtype ".
						" WHERE code='07')";
            Db::getInstance()->execute($query07);
    
            $query09 = " INSERT INTO " . _DB_PREFIX_ . "datafast_termtype(name,code,active) ".
						" SELECT 'Diferido sin Interés + Meses de Gracia','09',1 FROM (SELECT 1) t".
						" WHERE NOT EXISTS (SELECT code FROM  " . _DB_PREFIX_ . "datafast_termtype ".
						" WHERE code='09')";
            Db::getInstance()->execute($query09);

            $query21 = " INSERT INTO " . _DB_PREFIX_ . "datafast_termtype(name,code,active) ".
						" SELECT 'Diferido Plus','21',1 FROM (SELECT 1) t".
						" WHERE NOT EXISTS (SELECT code FROM  " . _DB_PREFIX_ . "datafast_termtype ".
						" WHERE code='21')";
            Db::getInstance()->execute($query21);

            $query22 = " INSERT INTO " . _DB_PREFIX_ . "datafast_termtype(name,code,active) ".
						" SELECT 'Diferido','22',1 FROM (SELECT 1) t".
						" WHERE NOT EXISTS (SELECT code FROM  " . _DB_PREFIX_ . "datafast_termtype ".
						" WHERE code='22')";
            Db::getInstance()->execute($query22);
			

    }
    public function createTableCustomerToken()
    {
        return Db::getInstance()->execute(
            'CREATE TABLE IF NOT EXISTS ' . _DB_PREFIX_ . 'datafast_customertoken (
            `id` INTEGER(11) NOT NULL PRIMARY KEY AUTO_INCREMENT,
            `customer_id` VARCHAR (100) DEFAULT NULL,
            `token` VARCHAR (200) ,
            `status` VARCHAR (100),
            `updated_at` DATETIME DEFAULT NULL)
            ENGINE = ' . _MYSQL_ENGINE_ . ' '
        );
    }

    public function createTablePaymentLinks()
    {
        return Db::getInstance()->execute(
            'CREATE TABLE IF NOT EXISTS ' . _DB_PREFIX_ . 'datafast_paymentlinks (
            `id_paymentlink` INTEGER(11) NOT NULL PRIMARY KEY AUTO_INCREMENT,
            `token` VARCHAR (64) NOT NULL,
            `reference` VARCHAR (191) DEFAULT NULL,
            `description` TEXT DEFAULT NULL,
            `amount` DECIMAL(20,6) NOT NULL,
            `amount_iva0` DECIMAL(20,6) DEFAULT 0,
            `amount_ivaimp` DECIMAL(20,6) DEFAULT 0,
            `amount_iva` DECIMAL(20,6) DEFAULT 0,
            `currency` VARCHAR (3) NOT NULL DEFAULT \'USD\',
            `link_type` VARCHAR (12) NOT NULL DEFAULT \'amount\',
            `product_refs` TEXT DEFAULT NULL,
            `status` VARCHAR (20) NOT NULL DEFAULT \'pending\',
            `id_order` INTEGER(11) DEFAULT NULL,
            `id_cart` INTEGER(11) DEFAULT NULL,
            `id_transaction` VARCHAR (100) DEFAULT NULL,
            `checkout_id` VARCHAR (100) DEFAULT NULL,
            `payer_name` VARCHAR (191) DEFAULT NULL,
            `payer_email` VARCHAR (191) DEFAULT NULL,
            `payer_dni` VARCHAR (20) DEFAULT NULL,
            `payer_phone` VARCHAR (40) DEFAULT NULL,
            `expires_at` DATETIME DEFAULT NULL,
            `paid_at` DATETIME DEFAULT NULL,
            `created_at` DATETIME DEFAULT NULL,
            `updated_at` DATETIME DEFAULT NULL,
            UNIQUE KEY `uniq_token` (`token`),
            KEY `idx_status` (`status`))
            ENGINE = ' . _MYSQL_ENGINE_ . ' '
        );
    }

   

    public function uninstall()
    {
        Configuration::deleteByName('DATAFAST_DEV');
        Configuration::deleteByName('DATAFAST_ENTITY_ID');
        Configuration::deleteByName('DATAFAST_BEARER_TOKEN');
        Configuration::deleteByName('DATAFAST_MID');
        Configuration::deleteByName('DATAFAST_TID');
        Configuration::deleteByName('DATAFAST_RISK');
        Configuration::deleteByName('DATAFAST_PROVEEDOR');
        Configuration::deleteByName('DATAFAST_ECI');
        Configuration::deleteByName('DATAFAST_PREFIJOTRX');
		Configuration::deleteByName('DATAFAST_CUSTOMERTOKEN');
        Configuration::deleteByName('DATAFAST_STYLE');
        Configuration::deleteByName('DATAFAST_CVV');
        Configuration::deleteByName('DATAFAST_PRODULR');
        Configuration::deleteByName('DATAFAST_DEVURL');
        Configuration::deleteByName('DATAFAST_VERSION');
        Configuration::deleteByName('DATAFAST_PAYLINK_EXPIRY_DAYS');
        Configuration::deleteByName('DATAFAST_PAYLINK_IVA_RATE');
        Configuration::deleteByName('DATAFAST_PAYLINK_CREATE_ORDER');
        Configuration::deleteByName('DATAFAST_PAYLINK_GENERIC_PRODUCT');


        PrestaShopLogger::addLog('Desinstalando el módulo de pagos de Datafast', 2);

        return parent::uninstall();
    }

    public function getContent()
    {
        $this->ensureHooksRegistered();
        // Garantiza la tabla de links de pago y columnas de billetera multi-tarjeta en instalaciones existentes (idempotente)
        $this->createTablePaymentLinks();
        DatafastCardWallet::ensureSchema();
        DatafastPaymentLink::ensureSchemaColumns();

        /**
         * If values have been submitted in the form, process.
         */
        $formUpdate = 0;
        if (Tools::isSubmit('submitUpdate')) {
            
           
            Configuration::updateValue('DATAFAST_DEV', Tools::getValue('DATAFAST_DEV'));
            Configuration::updateValue('DATAFAST_ENTITY_ID', Tools::getValue('DATAFAST_ENTITY_ID'));
            Configuration::updateValue('DATAFAST_BEARER_TOKEN', Tools::getValue('DATAFAST_BEARER_TOKEN'));
            Configuration::updateValue('DATAFAST_MID', Tools::getValue('DATAFAST_MID'));
            Configuration::updateValue('DATAFAST_TID', Tools::getValue('DATAFAST_TID'));
            Configuration::updateValue('DATAFAST_RISK', Tools::getValue('DATAFAST_RISK'));
            Configuration::updateValue('DATAFAST_PROVEEDOR', Tools::getValue('DATAFAST_PROVEEDOR'));
            Configuration::updateValue('DATAFAST_ECI', Tools::getValue('DATAFAST_ECI'));
            Configuration::updateValue('DATAFAST_PREFIJOTRX', Tools::getValue('DATAFAST_PREFIJOTRX'));
            Configuration::updateValue('DATAFAST_CUSTOMERTOKEN', Tools::getValue('DATAFAST_CUSTOMERTOKEN'));
            Configuration::updateValue('DATAFAST_STYLE', Tools::getValue('DATAFAST_STYLE'));
            Configuration::updateValue('DATAFAST_CVV', Tools::getValue('DATAFAST_CVV'));
            Configuration::updateValue('DATAFAST_PRODULR', Tools::getValue('DATAFAST_PRODULR'));
            Configuration::updateValue('DATAFAST_DEVURL', Tools::getValue('DATAFAST_DEVURL'));

 

            $conditions = array();
            $languages = Language::getLanguages(false);
            foreach ($languages as $lang) {
                if (Tools::getIsset('NW_CONDITIONS_' . $lang['id_lang'])) {
                    $conditions[$lang['id_lang']] = Tools::getValue('NW_CONDITIONS_' . $lang['id_lang']);
                }
            }

            Configuration::updateValue('NW_CONDITIONS', $conditions, true);
            $voucher = Tools::getValue('NW_VOUCHER_CODE');

            if ($voucher && !Validate::isDiscountName($voucher)) {
                $this->_html .= $this->displayError($this->trans('The voucher code is invalid.', array(), 'Admin.Notifications.Error'));
            } else {
                Configuration::updateValue('NW_VOUCHER_CODE', pSQL($voucher));
                $this->_html .= $this->displayConfirmation($this->trans('Settings updated', array(), 'Admin.Notifications.Success'));
            }

        }
        elseif (Tools::isSubmit('submitPaylinkWebhook')) {
            $webhookUrl = trim((string) Tools::getValue('DATAFAST_PAYLINK_WEBHOOK_URL'));
            Configuration::updateValue('DATAFAST_PAYLINK_WEBHOOK_URL', $webhookUrl);
            Configuration::updateGlobalValue('DATAFAST_PAYLINK_WEBHOOK_URL', $webhookUrl);
            $this->_html .= $this->displayConfirmation('URL de Webhook guardada exitosamente.');
        }
        elseif (Tools::isSubmit('submitCreatePaymentLink')) {
            $this->_html .= $this->processCreatePaymentLink();
        }
        elseif (Tools::isSubmit('cancelPaymentLink')) {
            $linkToken = (string) Tools::getValue('link_token');
            if ($linkToken !== '') {
                DatafastPaymentLink::markStatus($linkToken, DatafastPaymentLink::STATUS_CANCELLED);
                $this->_html .= $this->displayConfirmation('Link de pago cancelado.');
            }
        }
        else if (Tools::isSubmit('updatedatafast')) {
            $formUpdate=1;
            $this->_html .= $this->renderInstallmentsForm((int) Tools::getValue('id_installment'));
        } 
        else if (Tools::isSubmit('updateInstallments')) {
            $formUpdate=1;
            $this->_html .= $this->renderInstallmentsForm((int) Tools::getValue(0));
        } 
        else if (Tools::isSubmit('deletedatafast')) {
            $formUpdate = 0;
            $installments = new DatafastInstallments((int) Tools::getValue('id_installment'));
            if ($installments->id_installment > 0)
            {
                if ($installments->deleteInstallment()) {
                    $this->_html .= '<div class="conf confirm alert alert-success">Financiamiento eliminado.</div>';
                }
            }
        } 
        elseif (Tools::isSubmit('submitEditInstallments')) { 
  
            $installments = new DatafastInstallments((int) Tools::getValue('id_installment'));

            $installments->name = Tools::getValue('name_1');
            $installments->installments = Tools::getValue('installments');
            $installments->id_termtype = (int) Tools::getValue('id_termtype');
            $installments->active = Tools::getValue('active');
            $installments->deleted =  0;
           
                if ($installments->id_installment > 0)
                {
                    if ($installments->updateInstallment()) {
                        $this->_html .= '<div class="conf confirm alert alert-success">Financiamiento actualizado.</div>';
                    }
                }
                else
                {
                  
                    if ($installments->insertInstallment()) {
                        $this->_html .= '<div class="conf confirm alert alert-success">Financiamiento creado.</div>';
                    }
                }
        }
        elseif (Tools::isSubmit('viewTransactions')) { 
  
            $formUpdate=1;
            $this->_html .= $this->getTransactionsForm();
        }        
        elseif (Tools::isSubmit('viewDetails')) { 
  
            $formUpdate=1;
            $this->_html .= $this->getTransactionsForm();
           }
        elseif (Tools::isSubmit('viewDetailsTransaction')||Tools::isSubmit('refundDatafast')) { 

            $thisYear = (int) Date("Y");
            $years = '';
            for($i = $thisYear; $i >= $thisYear -10 ; $i--){
                $years .= "<option>$i</option>";
            }
            $months = '';
            for($i = 1; $i <= 12 ; $i++){
                $months .= "<option>$i</option>";
            }
            
         
            $messagerefundDatafast= "";
            $id_transaction = (int) Tools::getValue('id_transaction');
            $transactions = $this->getTransactions($id_transaction,0,0);

            if (empty($transactions)) {
                $this->_html .= '<div class="alert alert-danger">Transacción no encontrada.</div>';
                return $this->_html;
            }

                $cart_id = $transactions[0]['cart_id'] ?? '';
                $checkout_id = $transactions[0]['checkout_id'] ?? '';
                $updated_at = $transactions[0]['updated_at'] ?? '';
                $customer_id = $transactions[0]['customer_id'] ?? '';
                $merchantTransactionid = $transactions[0]['merchantTransactionid'] ?? '';
                $amount = round($transactions[0]['amount'] ?? 0,2);
                $result_code = $transactions[0]['result_code'] ?? '';
                $result_description = $transactions[0]['result_description'] ?? '';
                $extended_description = $transactions[0]['extended_description'] ?? '';
                $auth_code = $transactions[0]['auth_code'] ?? '';
                $batch_no = $transactions[0]['batch_no'] ?? '';
                $payment_type = $transactions[0]['payment_type'] ?? '';
                $reference_no = $transactions[0]['reference_no'] ?? '';
                $acquirer_code = $transactions[0]['acquirer_code'] ?? '';
                $interest = round($transactions[0]['interest'] ?? 0,2);
                $total_amount = round($transactions[0]['total_amount'] ?? 0,2);
                $transaction_id = $transactions[0]['transaction_id'] ?? '';
                $response = $transactions[0]['response'] ?? '';
                $acquirer_response = $transactions[0]['acquirer_response'] ?? '';
                $request_json = $transactions[0]['request_json'] ?? '';
                $response_json = $transactions[0]['response_json'] ?? '';
                $status = $transactions[0]['status'] ?? '';
                $status_name = $transactions[0]['status_name'] ?? '';
                $admin_diagnostic = Message::getAdminDiagnostic((string) $result_code, (string) $response_json);
            if (Tools::isSubmit('refundDatafast'))
            {
 
                $request = $this->getDatafastRequest(); 
              
                $request->setAmount( $transactions[0]['amount']);
                $request->setTransactionId( $transactions[0]['transaction_id']);
              
                $paymentService = new PaymentService();
              
                $refundResp = $paymentService->requestRefund($request);
                $objResponseRefund =  json_decode($refundResp, true);

                if (!is_array($objResponseRefund)) {
                    $objResponseRefund = [];
                }

                $refund_id= $objResponseRefund['id'] ?? '';
                $refund_referencedId= $objResponseRefund['referencedId'] ?? '';
                $refund_paymentType= $objResponseRefund['paymentType'] ?? '';
                $refund_amount= $objResponseRefund['amount'] ?? '';
                $refund_currency= $objResponseRefund['currency'] ?? '';
                $refund_descriptor= $objResponseRefund['descriptor'] ?? '';
                $refund_merchantTransactionId= $objResponseRefund['merchantTransactionId'] ?? '';
                $refund_resultCode= $objResponseRefund['result']['code'] ?? '';
                $refund_description= $objResponseRefund['result']['description'] ?? '';
                $refund_ExtendedDescription= $objResponseRefund['resultDetails']['ExtendedDescription'] ?? '';
                if ($refund_ExtendedDescription == "")
                {
                    $refund_ExtendedDescription = $refund_description;
                }
                $refund_clearingInstituteName= $objResponseRefund['resultDetails']['clearingInstituteName'] ?? '';
                $refund_ConnectorTxID1= $objResponseRefund['resultDetails']['ConnectorTxID1'] ?? '';
                $refund_ReferenceNbr = $objResponseRefund['resultDetails']['ReferenceNo'] ?? '';
                $refund_BatchNo = $objResponseRefund['resultDetails']['BatchNo'] ?? '';
                $refund_response = $objResponseRefund['resultDetails']['Response'] ?? '';
                $refund_authcode = $objResponseRefund['resultDetails']['AuthCode'] ?? '';
                $refund_acquirercode = $objResponseRefund['resultDetails']['AcquirerCode'] ?? '';
                $refund_totalamount = $objResponseRefund['resultDetails']['TotalAmount'] ?? '';
                $refund_interest = $objResponseRefund['resultDetails']['Interest'] ?? '';
                $refund_timestamp= $objResponseRefund['timestamp'] ?? '';
                $refund_status = "1";
                $refund_resp= $refundResp;


                $accepted = $this->validateTransactionRefund($refund_resultCode);

                if ($accepted==1)
                {

                        $query = 'UPDATE ' . _DB_PREFIX_ . 'datafast_transactions
                                    SET     status      =    2
                                    WHERE   id          =   ' . (int)$id_transaction.'
                                    AND     status       =   1';
                        Db::getInstance()->execute($query);

                        $messagerefundDatafast = '<div class="conf confirm alert alert-success">Registro reversado exitosamente.</div>';
                        $status  = "2";
                }
                else
                {
                        $messagerefundDatafast = '<div class="conf confirm alert alert-danger">Registro no reversado. Mensaje del banco: '.htmlspecialchars($refund_ExtendedDescription, ENT_QUOTES, 'UTF-8').'.</div>';
                }


                                $query = 'INSERT INTO ' . _DB_PREFIX_ . 'datafast_transactions
                                (`cart_id`, 
                                `customer_id`, 
                                `transaction_id`, 
                                `payment_type`,
                                `amount`,
                                `merchant_transactionId`,
                                `result_code`,
                                `result_description`,
                                `extended_description`,
                                `reference_no`,
                                `batch_no`,
                                `response`,
                                `auth_code`,
                                `acquirer_code`,
                                `total_amount`,
                                `interest`,
                                `timestamp`,
                                `response_json`,
                                `status`,
                                `updated_at`)
                                    VALUES (
                                    ' . (int)$cart_id . ',
                                    \'' . pSQL($customer_id) . '\',
                                    \'' . pSQL($refund_id) . '\',
                                    \'' . pSQL($refund_paymentType) . '\',
                                    \'' . pSQL($refund_amount) . '\',
                                    \'' . pSQL($refund_merchantTransactionId) . '\',
                                    \'' . pSQL($refund_resultCode) . '\',
                                    \'' . pSQL($refund_description) . '\',
                                    \'' . pSQL($refund_ExtendedDescription) . '\',
                                    \'' . pSQL($refund_ReferenceNbr) . '\',
                                    \'' . pSQL($refund_BatchNo) . '\',
                                    \'' . pSQL($refund_response) . '\',
                                    \'' . pSQL($refund_authcode) . '\',
                                    \'' . pSQL($refund_acquirercode) . '\',
                                    \'' . pSQL($refund_totalamount) . '\',
                                    \'' . pSQL($refund_interest) . '\',
                                    \'' . pSQL($refund_timestamp) . '\',
                                    \'' . pSQL($refund_resp) . '\',
                                    \'' . pSQL($refund_status) . '\',
                                    \'' . date('Y-m-d H:i:s') . '\'
                            )';
  
                      
                Db::getInstance()->execute($query);
               
            } 

            $formUpdate=1;
 
            $href_return = AdminController::$currentIndex . '&configure=' . $this->name.'&viewTransactions&token=' .Tools::getAdminTokenLite('AdminModules');
            $href_refund = AdminController::$currentIndex . '&configure=' . $this->name.'&refundDatafast&token=' .Tools::getAdminTokenLite('AdminModules'). '&id_transaction=' .$id_transaction;
 
            $this->smarty->assign(array(
                'cart_id' => $cart_id,
                'checkout_id' => $checkout_id,
                'updated_at' => $updated_at,
                'merchantTransactionid' => $merchantTransactionid,
                'amount' => $amount,
                'result_code' =>$result_code,
                'result_description' => $result_description,
                'extended_description' => $extended_description,
                'auth_code' => $auth_code,
                'batch_no' => $batch_no,
                'reference_no' => $reference_no,
                'acquirer_code' => $acquirer_code,
                'interest' => $interest,
                'total_amount' => $total_amount,
                'transaction_id' => $transaction_id,
                'payment_type' => $payment_type,
                'response' => $response,
                'acquirer_response' => $acquirer_response,
                'request_json' => $request_json,
                'response_json' => $response_json,
                'admin_diagnostic' => $admin_diagnostic,
                'href_return' => $href_return,
                'href_refund' => $href_refund,
                'status' => $status,
                'messagerefundDatafast' =>$messagerefundDatafast,
                'allYearOptions' => $years,
                'allMonthOptions' => $months 
            )); 
            return $this->display(__FILE__, 'views/templates/admin/transactionsDetail.tpl');

        }         
        else if (((bool)Tools::isSubmit('submitDatafastPaymentModule')) == true) {
            $this->postProcess();
            
        }
        elseif (Tools::isSubmit('info_testing')) {  
            $href_return = AdminController::$currentIndex . '&configure=' . $this->name.'&token=' .Tools::getAdminTokenLite('AdminModules');
            $IPServidor = gethostbyname($this->urlServer());
            $IPCliente =$this->get_client_ip();
            $this->smarty->assign(array(
                'IPServidor' => $IPServidor,
                'IPCliente' => $IPCliente,
                'base_url' => $this->context->shop->getBaseURL(true),
                'href_return' => $href_return
            )); 
            return $this->display(__FILE__, 'views/templates/admin/info_testing.tpl'); 
        }  
        elseif (Tools::isSubmit('recoverTransactions')) {  
            $href_return = AdminController::$currentIndex . '&configure=' . $this->name.'&token=' .Tools::getAdminTokenLite('AdminModules');
            $IPServidor = gethostbyname($this->urlServer());
            $IPCliente =$this->get_client_ip();
            $duplicates = [];
            $errorsTrxs = [];
            $success = [];
            if(isset($_POST['trxs']))
                $trxs = explode(';',$_POST['trxs']);
            if(isset($trxs)){
                foreach ($trxs as $key => $value) {  
                    $table_name = _DB_PREFIX_  . 'datafast_transactions';  
                    $sqlCount = '
                    SELECT COUNT(id)    AS Count
                    FROM '.$table_name.'
                    WHERE transaction_id = \''.pSQL($value).'\'';
                    $count = Db::getInstance()->executeS($sqlCount);  
                        $count = $count[0]['Count']; 
                    if ($count > 0)
                        $duplicates[] = $value;
                    else{
                        $response = $this->searchTransactionByPaymentId($value); 
                        if(!isset($response['id']))
                            $errorsTrxs[] = $value;
                        else{
                            $success[] = $value; 
                            $query = 'INSERT INTO ' . _DB_PREFIX_ . 'datafast_transactions
                                                 ( 
                                                 `customer_id`, 
                                                 `transaction_id`,  
                                                 `payment_type`,
                                                 `payment_brand`,
                                                 `amount`,
                                                 `merchant_transactionId`,
                                                 `result_code`,
                                                 `result_description`,
                                                 `extended_description`,
                                                 `acquirer_response`,
                                                 `response`,
                                                 `auth_code`,
                                                 `acquirer_code`,
                                                 `batch_no`,
                                                 `interest`,
                                                 `total_amount`,
                                                 `reference_no`,
                                                 `bin`,
                                                 `last_4_Digits`,
                                                 `email`,
                                                 `shopper_mid`,
                                                 `shopper_tid`,
                                                 `timestamp`, 
                                                 `response_json`,
                                                 `status`,
                                                 `updated_at` )
                                                     VALUES (
                                                        \'' . pSQL($response['customer']['merchantCustomerId'] ?? '') . '\',
                                                        \'' . pSQL($response['id'] ?? '') . '\',
                                                        \'' . pSQL($response['paymentType'] ?? '') . '\',
                                                        \'' . pSQL($response['paymentBrand'] ?? '') . '\',
                                                        \'' . pSQL(str_replace(',', '', $response['amount'] ?? '')) . '\',
                                                        \'' . pSQL($response['merchantTransactionId'] ?? '') . '\',
                                                        \'' . pSQL($response['result']['code'] ?? '') . '\',
                                                        \'' . pSQL($response['result']['description'] ?? '') . '\',
                                                        \'' . pSQL($response['resultDetails']['ExtendedDescription'] ?? '') . '\',
                                                        \'' . pSQL($response['resultDetails']['AcquirerResponse'] ?? '') . '\',
                                                        \'' . pSQL($response['resultDetails']['response'] ?? '') . '\',
                                                        \'' . pSQL($response['resultDetails']['AuthCode'] ?? '') . '\',
                                                        \'' . pSQL($response['resultDetails']['AcquirerCode'] ?? '') . '\',
                                                        \'' . pSQL($response['resultDetails']['BatchNo'] ?? '') . '\',
                                                        \'' . pSQL(str_replace(',', '', $response['resultDetails']['Interest'] ?? '')) . '\',
                                                        \'' . pSQL(str_replace(',', '', $response['resultDetails']['TotalAmount'] ?? '')) . '\',
                                                        \'' . pSQL($response['resultDetails']['ReferenceNo'] ?? '') . '\',
                                                        \'' . pSQL($response['card']['bin'] ?? '') . '\',
                                                        \'' . pSQL($response['card']['last4Digits'] ?? '') . '\',
                                                        \'' . pSQL($response['customer']['email'] ?? '') . '\',
                                                        \'' . pSQL($response['customParameters']['SHOPPER_MID'] ?? '') . '\',
                                                        \'' . pSQL($response['customParameters']['SHOPPER_TID'] ?? '') . '\',
                                                        \'' . pSQL($response['timestamp'] ?? '') . '\',
                                                        \'' . pSQL(json_encode($response, true)) . '\',
                                                        \'' . ((isset($response['result']['code']) &&
                                                        ($response['result']['code'] == "000.000.000" ||
                                                        $response['result']['code'] == "000.200.100" ||
                                                        $response['result']['code'] == "000.100.112" ||
                                                        $response['result']['code'] == "000.100.110") ? 1 : 0)) . '\',
                                                        \'' . date('Y-m-d H:i:s') . '\'
                                             )';
                            Db::getInstance()->execute($query);
                        }
                    }
                }  
            }
            $this->smarty->assign(array(
                'IPServidor' => $IPServidor,
                'IPCliente' => $IPCliente, 
                'href_return' => $href_return,
                'errorsTrxs' => $errorsTrxs,
                'success' => $success,
                'duplicates' => $duplicates
            )); 
            return $this->display(__FILE__, 'views/templates/admin/recoverTransactions.tpl'); 
        }   

        if ($formUpdate !== 1)
        {
            $this->context->smarty->assign('module_dir', $this->_path);
            $this->context->smarty->assign('web_url', $this->context->link->getModuleLink($this->name, 'status', array(), true));
            $this->_html .= $this->context->smarty->fetch($this->local_path . 'views/templates/admin/configure.tpl');

            $this->_html .= $this->getTransactionsPreview();
            $this->_html .= $this->getPaymentLinksForm();
            $this->_html .= $this->getPaymentLinksList();
            $this->_html .= $this->getConfigForm();
            $this->_html .= $this->getConfigFormInstallments();

            /* Fix PS9: confirm_link() fue removido pero list_action_delete.tpl lo usa en onclick.
               Reescribimos los enlaces de eliminar con event listeners propios. */
            $this->_html .= "<script type='text/javascript'>
                window.confirm_link = function(header, msg, yes, no, url, cancel) {
                    if (confirm(msg)) { window.location.href = url; }
                };
                document.querySelectorAll('a.delete[onclick]').forEach(function(link) {
                    var oc = link.getAttribute('onclick') || '';
                    if (oc.indexOf('confirm_link') === -1) return;
                    var m = oc.match(/'([^']*)'\s*,\s*'#'\s*\)/);
                    if (m) {
                        var url = m[1];
                        link.removeAttribute('onclick');
                        link.setAttribute('href', url);
                        link.addEventListener('click', function(e) {
                            if (!confirm('¿Eliminar este financiamiento?')) {
                                e.preventDefault();
                            }
                        });
                    }
                });
            </script>";

            $this->_html .= $this->getInfoBannerPreview();
            $this->_html .= $this->getRecoverTransactionsBannerPreview();


        }
        return $this->_html;
    }

    private function urlServer(): string
    {
        $url = str_replace(array('https://','http://'),'', Tools::getShopDomainSsl(true) ); 
        return $url;
    } 
    private function get_client_ip(): string
    {
        $ipaddress = '';
        if (isset($_SERVER['HTTP_CLIENT_IP']))
            $ipaddress = $_SERVER['HTTP_CLIENT_IP'];
        else if(isset($_SERVER['HTTP_X_FORWARDED_FOR']))
            $ipaddress = $_SERVER['HTTP_X_FORWARDED_FOR'];
        else if(isset($_SERVER['HTTP_X_FORWARDED']))
            $ipaddress = $_SERVER['HTTP_X_FORWARDED'];
        else if(isset($_SERVER['HTTP_FORWARDED_FOR']))
            $ipaddress = $_SERVER['HTTP_FORWARDED_FOR'];
        else if(isset($_SERVER['HTTP_FORWARDED']))
            $ipaddress = $_SERVER['HTTP_FORWARDED'];
        else if(isset($_SERVER['REMOTE_ADDR']))
            $ipaddress = $_SERVER['REMOTE_ADDR'];
        else
            $ipaddress = 'UNKNOWN';
        return $ipaddress;
    } 

    private function validateTransactionRefund(string $resultCode): bool
    {
		
        $testMode = Configuration::get('DATAFAST_DEV', null);
        $validTransaction = false;

        if (in_array($resultCode, Constants::TRANSACTION_APPROVED_TEST) && $testMode) {
            $validTransaction = true;
        }
        if ($resultCode == Constants::TRANSACTION_APPROVED_PROD && !$testMode) {
            $validTransaction = true;
        }
        return $validTransaction;
    }


    public function renderInstallmentsForm($id_installment = 0)
    {
        $types = datafastInstallments::getTermTypes();
        $query = [];
        foreach ($types as $key => $value) {
            $query[] = [
                    'idTermType' => $key,
                    'nameTermType' => $value,
                ];
        } 
        
        $this->_html .= "<script type='text/javascript'>
                window.addEventListener('load', (event) => {
                    console.log('Running...');

                    /*  Asignar atributo type = number para el input Meses */
                    jQuery('#installments').attr('type', 'number');

                    /*  Bloquear Meses si al iniciar pagina Tipo de Credito es Corriente */
                    var type_credit = $('#id_termtype').val();
                    if(type_credit == '1'){
                        jQuery('#installments').attr('readonly', true)
                    }  
                    
                    /* Si se modifica no se manda Meses a 0, en caso de que sea vaya a crear Meses sera 0  */
                    if(jQuery('#installments').val().length==0){
                        jQuery('#installments').val(0);
                    }

                    /* Si Tipo de Credito es Corriente se bloquea los Meses y los Meses se setea 0  */
                    jQuery('#id_termtype').on('change', function() {
                        var campo = document.getElementById('installments');
                        if(this.value=='1'){
                            jQuery('#installments').attr('readonly', true)
                            jQuery('#installments').val(0);
                            campo.style.border = '1px solid #bbcdd2';
                        }
                        else {
                            jQuery('#installments').attr('readonly', false)
                        }
                    })

                    /*  Validación (borde y no dejar guardar) campo Meses si esta vacio */
                    $('document').ready(function() {
                        $('#datafast_form_submit_btn').click(function(e){  
                            var campoEtiqueta = document.getElementById('name_1');  
                            if ($('#name_1').val().length == 0) {
                                campoEtiqueta.style.border = '1px solid red';
                            return false;
                            }
                        });                  
                    });

                    /*  Validación (borde y no dejar guardar) campo Etiqueta si esta vacio */
                    $('document').ready(function() {
                        $('#datafast_form_submit_btn').click(function(e){  
                            var campoMeses = document.getElementById('installments');                        
                            if ($('#installments').val().length == 0) {
                                campoMeses.style.border = '1px solid red';
                                return false;
                            }
                        });                  
                    });

                    /*  Eventos Keyup para Etiqueta, sacar borde cuando escriba una letra en el input */
                    document.getElementById('name_1').addEventListener('keyup', myFunction);
                    function myFunction() {
                        var campo = document.getElementById('name_1');
                    if (campo.value != '') {
                        campo.style.border = '1px solid #bbcdd2';
                        }
                    }
                    /*  Eventos Keyup para Meses, sacar borde cuando escriba una letra en el input */
                    document.getElementById('installments').addEventListener('keyup', myFunction1);
                        function myFunction1() {
                            var campo = document.getElementById('installments');
                        if (campo.value != '') {                        
                            campo.style.border = '1px solid #bbcdd2';
                        }
                    }
                    /*  Sacar el borde cuando ingrese un numero por el contador  */
                    jQuery('#installments').on('change', function() {
                        var campo = document.getElementById('installments');
                        if(this.value!=''){
                            campo.style.border = '1px solid #bbcdd2';
                        }
                    })
            });
            </script>"; 

        $fields_form_1 = [
            'form' => [
                'legend' => [
                    'title' => 'TIPOS DE CRÉDITO HABILITADOS',
                    'icon' => 'icon-cogs',
                ],
                'input' => [
                    [
                        'type' => 'hidden',
                        'name' => 'id_installment',
                    ],
                    [
                        'type' => 'text', 
                        'label' => 'Etiqueta',
                        'name' => 'name_1',
                        'desc' => 'Nombre de etiqueta del tipo de crédito',
                        'class' => 'form-control'
                    ],
                    [
                        'type' => 'text', 
                        'label' => 'Meses de Crédito',
                        'name' => 'installments', 
                        'desc' => 'Ingrese los meses de crédito que se habilitará',
                        'class' => 'form-control'

                    ],
                    [
                        'type' => 'select',
                        'name' => 'id_termtype',
                        'label' => 'Tipo de Crédito',
                        'options' => [
                                        'query' => $query,
                                        'id' => 'idTermType',
                                        'name' => 'nameTermType',
                                    ],
                    ],
                    [
                        'type' => 'switch',
                        'is_bool' => true, //retro compat 1.5
                        'label' => 'Activo',
                        'name' => 'active',
                        'values' => [
                                        [
                                            'id' => 'active_on',
                                            'value' => 1,
                                            'label' => 'Si',
                                        ],
                                        [
                                            'id' => 'active_off',
                                            'value' => 0,
                                            'label' => 'No',
                                        ],
                                    ],
                    ],
                ],
            'submit' => [
                'title' => 'Guardar',
                'class' => 'btn btn-default pull-right',
                'name' => 'submitEditInstallments',
                ],
            'buttons' => array(
                array(
                    'href' => $this->context->link->getAdminLink('AdminModules', false, [], ['configure' => $this->name, 'tab_module' => $this->tab, 'module_name' => $this->name]) . '&token=' .Tools::getAdminTokenLite('AdminModules'),
                    'title' => $this->l('Regresar'),
                    'icon' => 'process-icon-back'
                ))
            ]
        ];

        
        $installments = new datafastInstallments((int) $id_installment);

        $helper = new HelperForm();
        $helper->show_toolbar = false;
        $helper->table = $this->name;
        $lang = new Language((int) Configuration::get('PS_LANG_DEFAULT'));
        $helper->default_form_language = $lang->id;
        $helper->module = $this;
        $helper->allow_employee_form_lang = Configuration::get('PS_BO_ALLOW_EMPLOYEE_FORM_LANG') ? Configuration::get('PS_BO_ALLOW_EMPLOYEE_FORM_LANG') : 0;
        $helper->identifier = $this->identifier;
        $helper->submit_action = 'submitEditInstallments';
        $helper->currentIndex = $this->context->link->getAdminLink('AdminModules', false, [], ['configure' => $this->name, 'tab_module' => $this->tab, 'module_name' => $this->name]);
        $helper->token = Tools::getAdminTokenLite('AdminModules');
        
        
      
        $helper->tpl_vars = [
            'fields_value' => $this->getInstallmentFieldsValues($id_installment),
            'languages' => $this->context->controller->getLanguages(),
            'id_language' => $this->context->language->id,
        ];
        return $helper->generateForm([$fields_form_1]);
    }

    public function getInstallmentFieldsValues($id_installment = 0)
    {
        
        $installment = new DatafastInstallments($id_installment);
        return [
                    'id_installment' => $installment->id_installment,
                    'id_termtype' => $installment->id_termtype,
                    'installments' => $installment->installments,
                    'name_1' => $installment->name,
                    'installments_1' => $installment->installments,
                    'active' => $installment->active
                ];
    }

 

    /**
     * Save form data.
     */
    protected function postProcess()
    {

        $logger = $this->getLogger();
        if ($logger) {
            $logger->info('Configuración del módulo de Datafast cambiado!');
        }

        PrestaShopLogger::addLog('Parámetros del módulo de Datafast modificados', 2);
        $form_values = $this->getConfigFormValues();

        foreach (array_keys($form_values) as $key) {
            Configuration::updateValue($key, Tools::getValue($key));
        }
    }

    /**
     * @return Logger
     */
    private function getLogger(): ?Logger
    {
        try {
            $this->checkForLogsFolder();
            $logger = new Logger('Configuration');
            $logger->pushHandler(new StreamHandler(Constants::LOGGER_FILE, Logger::DEBUG));
            return $logger;
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function logError(string $message): void
    {
        try {
            $logger = $this->getLogger();
            if ($logger) {
                $logger->error($message);
            }
        } catch (\Throwable $e) {
            // Monolog no disponible
        }
        try {
            PrestaShopLogger::addLog('[Datafast] ' . $message, 3);
        } catch (\Throwable $e) {
            // PrestaShopLogger no disponible
        }
    }

    /**
     * Set values for the inputs.
     */
    protected function getConfigFormValues()
    {
        return array(
            'DATAFAST_DEV' => Configuration::get('DATAFAST_DEV', true),
            'DATAFAST_ENTITY_ID' => Configuration::get('DATAFAST_ENTITY_ID', null),
            'DATAFAST_BEARER_TOKEN' => Configuration::get('DATAFAST_BEARER_TOKEN', null),
            'DATAFAST_MID' => Configuration::get('DATAFAST_MID', null),
            'DATAFAST_TID' => Configuration::get('DATAFAST_TID', null),
            'DATAFAST_RISK' => Configuration::get('DATAFAST_RISK', null),
            'DATAFAST_PROVEEDOR' => Configuration::get('DATAFAST_PROVEEDOR', null),
            'DATAFAST_ECI' => Configuration::get('DATAFAST_ECI', null),
            'DATAFAST_PREFIJOTRX' => Configuration::get('DATAFAST_PREFIJOTRX', null),
			'DATAFAST_CUSTOMERTOKEN' => Configuration::get('DATAFAST_CUSTOMERTOKEN', null),
            'DATAFAST_STYLE' => Configuration::get('DATAFAST_STYLE', null),
            'DATAFAST_CVV' => Configuration::get('DATAFAST_CVV', null),
            'DATAFAST_PRODULR' => Configuration::get('DATAFAST_PRODULR', null),
            'DATAFAST_DEVURL' => Configuration::get('DATAFAST_DEVURL', null),
            'DATAFAST_VERSION' => $this->version
        );
    }

    /**
     * Create the form that will be displayed in the configuration of your module.
     */
    protected function renderForm()
    {
        $helper = new HelperForm();

        $helper->show_toolbar = false;
        $helper->table = $this->table;
        $helper->module = $this;
        $helper->default_form_language = $this->context->language->id;
        $helper->allow_employee_form_lang = Configuration::get('PS_BO_ALLOW_EMPLOYEE_FORM_LANG', 0);

        $helper->identifier = $this->identifier;
        $helper->submit_action = 'submitDatafastPaymentModule';
        $helper->currentIndex = $this->context->link->getAdminLink('AdminModules', false)
            . '&configure=' . $this->name . '&tab_module=' . $this->tab . '&module_name=' . $this->name;
        $helper->token = Tools::getAdminTokenLite('AdminModules');

        $helper->tpl_vars = array(
            'fields_value' => $this->getConfigFormValues(), /* Add values for your inputs */
            'languages' => $this->context->controller->getLanguages(),
            'id_language' => $this->context->language->id,
        );

        if (Currency::getDefaultCurrency()->iso_code == 'USD') {
            return $helper->generateForm(array($this->getConfigForm(),$this->getConfigFormInstallments(),$this->getTransactionsForm()));
        }

        return $this->displayError('La moneda predeterminada de la tienda debe ser USD para configurar Datafast.');

    }

    /**
     * Create the structure of your form USD.
     */
    protected function getConfigForm()
    {
         $fields_form =  array(
            'form' => array(
                'legend' => array(
									'title' => $this->trans('Configuracion', array(), 'Admin.Global'), 
									'icon' => 'icon-cogs',
								 ),
				'input' => array(
                                    array(
                                        'col' => 3,
                                        'type' => 'text',
                                        'desc' => $this->l('Versión del Plugin'),
                                        'name' => 'DATAFAST_VERSION',
                                        'readonly' => 'readonly',
                                        'label' => $this->l('Versión'),
                                    ),
									array(
										'type' => 'switch',
										'label' => $this->l('Ambiente de Pruebas'),
										'name' => 'DATAFAST_DEV',
										'is_bool' => true,
										'desc' => $this->l('Usar el módulo en ambiente de pruebas'),
										'values' => array(
											array(
												'id' => 'active_on',
												'value' => true,
												'label' => $this->l('Enabled'),
											),
											array(
												'id' => 'active_off',
												'value' => false,
												'label' => $this->l('Disabled')
											)
										),
									),
									array(
										'col' => 3,
										'type' => 'text',
										'desc' => $this->l('Ingrese el valor de Entity ID'),
										'name' => 'DATAFAST_ENTITY_ID',
										'label' => $this->l('Entity ID'),
									),
									array(
										'col' => 3,
										'type' => 'text',
										'desc' => $this->l('Ingrese el valor de Authorization Bearer'),
										'name' => 'DATAFAST_BEARER_TOKEN',
										'label' => $this->l('Authorization'),
									),
									array(
										'col' => 3,
										'type' => 'text',
										'desc' => $this->l('Ingrese el valor de MID'),
										'name' => 'DATAFAST_MID',
										'label' => $this->l('MID'),
									),
									array(
										'col' => 3,
										'type' => 'text',
										'desc' => $this->l('Ingrese el valor de TID'),
										'name' => 'DATAFAST_TID',
										'label' => $this->l('TID'),
									),
									array(
										'col' => 3,
										'type' => 'text',
										'desc' => $this->l('Ingrese el valor de RISK'),
										'name' => 'DATAFAST_RISK',
										'label' => $this->l('RISK'),
									)
									,
									array(
										'col' => 3,
										'type' => 'text',
										'desc' => $this->l('Ingrese el valor de PROVEEDOR (SHOPPER_PSERV)'),
										'name' => 'DATAFAST_PROVEEDOR',
										'label' => $this->l('PROVEEDOR'),
									)
									,
									array(
										'col' => 3,
										'type' => 'text',
										'desc' => $this->l('Ingrese el valor de ECI (SHOPPER_ECI)'),
										'name' => 'DATAFAST_ECI',
										'label' => $this->l('ECI'),
									)
									,
									array(
										'col' => 3,
										'type' => 'text',
										'desc' => $this->l('Ingrese el prefijo de las transacciones'),
										'name' => 'DATAFAST_PREFIJOTRX',
										'label' => $this->l('PREFIJO TRX'),
									)
									 ,
									 array(
										'type' => 'switch',
										'label' => $this->l('Tokeniza tarjetas'),
										'name' => 'DATAFAST_CUSTOMERTOKEN',
										'is_bool' => true,
										'desc' => $this->l('Tokenizar las tarjetas de los clientes'),
										'values' => array(
											array(
												'id' => 'active_on',
												'value' => true,
												'label' => $this->l('Enabled'),
											),
											array(
												'id' => 'active_off',
												'value' => false,
												'label' => $this->l('Disabled')
											)
										)),
                                        array(
                                           'type' => 'switch',
                                           'label' => $this->l('Diseño Default'),
                                           'name' => 'DATAFAST_STYLE',
                                           'is_bool' => true,
                                           'desc' => $this->l('Selecciona el diseño default o plain del botón'),
                                           'values' => array(
                                               array(
                                                   'id' => 'active_on',
                                                   'value' => true,
                                                   'label' => $this->l('Enabled'),
                                               ),
                                               array(
                                                   'id' => 'active_off',
                                                   'value' => false,
                                                   'label' => $this->l('Disabled')
                                               )
                                            )), 
                                        array(
                                           'type' => 'switch',
                                           'label' => $this->l('Requiere CVV'),
                                           'name' => 'DATAFAST_CVV',
                                           'is_bool' => true,
                                           'desc' => $this->l('Selecciona si requiere CVV'),
                                           'values' => array(
                                               array(
                                                   'id' => 'active_on',
                                                   'value' => true,
                                                   'label' => $this->l('Enabled'),
                                               ),
                                               array(
                                                   'id' => 'active_off',
                                                   'value' => false,
                                                   'label' => $this->l('Disabled')
                                               )
                                               )),
                                        array(
                                            'type' => 'select', 
                                            'lang' => true,
                                            'label' => $this->l('Url de Desarrollo'),
                                            'name' => 'DATAFAST_DEVURL', 
                                            'desc' =>  $this->l('Url de Desarrollo'),
                                            'options' => array(
                                                'query' => array( 
                                                    array( 
                                                      'id_option' => 2, 
                                                      'name' => Environment::TEST2
                                                    ), 
                                                    array( 
                                                      'id_option' => 1,  
                                                      'name' =>  Environment::TEST 
                                                    ), 
                                                  ), 
                                                'id' => 'id_option',  
                                                'name' => 'name' 
                                            ),  
                                        ),
                                        array(
                                            'type' => 'select', 
                                            'lang' => true,
                                            'label' => $this->l('Url de Producción'),
                                            'name' => 'DATAFAST_PRODULR', 
                                            'desc' =>  $this->l('Url de Producción'),
                                            'options' => array(
                                                'query' => array( 
                                                    array( 
                                                      'id_option' => 2, 
                                                      'name' => Environment::PRODUCTION2
                                                    ), 
                                                    array( 
                                                      'id_option' => 1,  
                                                      'name' =>  Environment::PRODUCTION 
                                                    ), 
                                                  ), 
                                                'id' => 'id_option',  
                                                'name' => 'name' 
                                            ),  
                                        )
									
								 
							),
				 
                            'submit' => array(
                                'title' => $this->trans('Save', array(), 'Admin.Actions'),
                                'class' => 'btn btn-default pull-right',
					),
            ), 
        );
		
		$helper = new HelperForm();
        $helper->show_toolbar = false;
        $helper->table = $this->table;

        $lang = new Language((int) Configuration::get('PS_LANG_DEFAULT'));
        $helper->default_form_language = $lang->id;
        $helper->allow_employee_form_lang = Configuration::get('PS_BO_ALLOW_EMPLOYEE_FORM_LANG') ? Configuration::get('PS_BO_ALLOW_EMPLOYEE_FORM_LANG') : 0;
        $helper->identifier = $this->identifier;
        $helper->submit_action = 'submitUpdate';
        $helper->currentIndex = $this->context->link->getAdminLink('AdminModules', false) . '&configure=' . $this->name . '&tab_module=' . $this->tab . '&module_name=' . $this->name;
        $helper->token = Tools::getAdminTokenLite('AdminModules');
        $helper->tpl_vars = array(
            'fields_value' => $this->getConfigFormValues(),
            'languages' => $this->context->controller->getLanguages(),
            'id_language' => $this->context->language->id,
        );

	  return $helper->generateForm(array($fields_form));
    }

    protected function getTransactionsPreview()
    {
        
        $this->smarty->assign(array(
            'href' => $this->context->link->getAdminLink('AdminModules', false) . '&configure=' . $this->name . '&viewTransactions&token=' .Tools::getAdminTokenLite('AdminModules'),
            'action' => $this->trans('View', array(), 'Admin.Actions'),
            'disable' => false,
        ));


        return $this->display(__FILE__, 'views/templates/admin/transactions.tpl');
    }
    protected function getInfoBannerPreview()
    {

        $this->smarty->assign(array(
            'href' => $this->context->link->getAdminLink('AdminModules', false) . '&configure=' . $this->name . '&info_testing&token=' .Tools::getAdminTokenLite('AdminModules'),
            'action' => $this->trans('View', array(), 'Admin.Actions'),
            'disable' => false,
        ));
  

        return $this->display(__FILE__, 'views/templates/admin/infoBanner.tpl');
    }
    protected function getRecoverTransactionsBannerPreview()
    {
        
        $this->smarty->assign(array(
            'href' => $this->context->link->getAdminLink('AdminModules', false) . '&configure=' . $this->name . '&recoverTransactions&token=' .Tools::getAdminTokenLite('AdminModules'),
            'action' => $this->trans('View', array(), 'Admin.Actions'),
            'disable' => false,
        ));


        return $this->display(__FILE__, 'views/templates/admin/recoverTransactionsBanner.tpl');
    }
    

	 public function getConfigFieldsValues()
    {
        $conditions = array();
        $languages = Language::getLanguages(false);
        foreach ($languages as $lang) {
            $conditions[$lang['id_lang']] = Tools::getValue(
                'NW_CONDITIONS_' . $lang['id_lang'],
                Configuration::get('NW_CONDITIONS', $lang['id_lang']
                )
            );
        }

        return array(
            'NW_VERIFICATION_EMAIL' => Tools::getValue('NW_VERIFICATION_EMAIL', Configuration::get('NW_VERIFICATION_EMAIL')),
            'NW_CONFIRMATION_EMAIL' => Tools::getValue('NW_CONFIRMATION_EMAIL', Configuration::get('NW_CONFIRMATION_EMAIL')),
            'NW_VOUCHER_CODE' => Tools::getValue('NW_VOUCHER_CODE', Configuration::get('NW_VOUCHER_CODE')),
            'NW_CONDITIONS' => $conditions,
            'COUNTRY' => Tools::getValue('COUNTRY'),
            'SUSCRIBERS' => Tools::getValue('SUSCRIBERS'),
            'OPTIN' => Tools::getValue('OPTIN'),
            'action' => 'customers',
        );
    }
    public function displayViewCustomerLink($id, $token = null, $name = null)
    {
        $this->smarty->assign(array(
            'href' => 'index.php?controller=AdminCustomers&id_customer=' . (int) $id . '&updatecustomer&token=' . Tools::getAdminTokenLite('AdminModules'),
            'action' => $this->trans('View', array(), 'Admin.Actions'),
            'disable' => !((int) $id > 0),
        ));
  

        return $this->display(__FILE__, 'views/templates/admin/list_action_viewtype.tpl');
    }

	 protected function getConfigFormInstallments()
    {
        /* Retrieve list data */
        $subscribers = $this->getInstallments();
        $helper_list = new HelperList();
        $helper_list->listTotal = count($subscribers);

        $fields_list = array(
            'id_installment' => array(
                'title' => $this->trans('ID', array(), 'Admin.Global'),
                'name' => 'id_installment',
                'search' => false,
            ),
            'name' => array(
                'title' => $this->trans('Etiqueta', array(), 'Admin.Global'),
                'name' => 'name',
                'search' => false,
            ),
            'installments' => array(
                'title' => $this->trans('Meses', array(), 'Admin.Global'),
                'name' => 'installments',
                'search' => false,
            ),
            'id_termtype' => array(
                'title' => $this->trans('Tipo de Crédito', array(), 'Admin.Global'),
                'name' => 'id_termtype',
                'search' => false,
            )
        );

        if (!Configuration::get('PS_MULTISHOP_FEATURE_ACTIVE')) {
            unset($fields_list['shop_name']);
        }

        
        $helper_list->shopLinkType = '';
        $helper_list->simple_header = false;
        $helper_list->actions = ['edit', 'delete'];
        $helper_list->show_toolbar = true;
        $helper_list->toolbar_btn['new'] = [
            'href' => $this->context->link->getAdminLink('AdminModules', true
                                                        ,[]
                                                        ,[
                                                            'configure' => $this->name
                                                            , 'module_name' => $this->name
                                                            , 'updateInstallments' => ''
                                                        ]),
            'desc' => "Añadir nuevo tipo de crédito",
        ];
        $helper_list->module = $this;
        $helper_list->identifier = 'id_installment';

        $helper_list->title = 'Tipos de Crédito Habilitados';
        $helper_list->table = $this->name ;
        $helper_list->token = Tools::getAdminTokenLite('AdminModules');
        $helper_list->currentIndex = AdminController::$currentIndex . '&configure=' . $this->name;
 
        return $helper_list->generateList($subscribers, $fields_list);
    }


    protected function getTransactionsForm()
    {
       
        $thisYear = (int) Date("Y");
        $thisMonth = (int) Date("m");

        $txtOrden = '';
        $txtIdTrx = '';
        $action = Tools::getValue('subaction');
        if ($action =="viewData")
        {
            $yearSearch = Tools::getValue('year');
            $monthSearch = Tools::getValue('month');
            $txtOrden = Tools::getValue('txtOrden');
            $txtIdTrx = Tools::getValue('txtIdTrx');
        }
        else
        {
            $yearSearch = $thisYear;
            $monthSearch = $thisMonth;
        }
        

        $years = '<option value="0">-Todos-</option>';
        for($i = $thisYear; $i >= $thisYear -3 ; $i--){
            $selectedYear ="";
            if  ($yearSearch == $i)
            {
                $selectedYear ="selected";
            }

            $years .= "<option ".$selectedYear ."  value='".$i."'>".$i."</option>";
        }
        $months = '<option value="0">-Todos-</option>';
        for($i = 1; $i <= 12 ; $i++){
            $selectedMonth ="";
            if  ($monthSearch == $i)
            {
                $selectedMonth ="selected";
            }
            $months .= "<option ".$selectedMonth ."  value='".$i."'>".$i."</option>";
        }
        
        
     

        $transactions = $this->getTransactions(0,$yearSearch,$monthSearch,$txtOrden,$txtIdTrx);
        $idxTrx=0;
        $data = [];

        if ($transactions) {
            foreach ($transactions as $row) {
                $data[$idxTrx]['id_transaction'] = $row['id_transaction'] ?? '';
                $data[$idxTrx]['cart_id'] = $row['cart_id'] ?? '';
                $data[$idxTrx]['updated_at'] = $row['updated_at'] ?? '';
                $data[$idxTrx]['checkout_id'] = $row['checkout_id'] ?? '';
                $data[$idxTrx]['payment_type'] = $row['payment_type'] ?? '';
                $data[$idxTrx]['amount'] = $row['amount'] ?? '';
                $data[$idxTrx]['result_code'] = $row['result_code'] ?? '';
                $data[$idxTrx]['result_description'] = $row['result_description'] ?? '';
                $data[$idxTrx]['extended_description'] = $row['extended_description'] ?? '';
                $data[$idxTrx]['auth_code'] = $row['auth_code'] ?? '';
                $data[$idxTrx]['batch_no'] = $row['batch_no'] ?? '';
                $data[$idxTrx]['reference_no'] = $row['reference_no'] ?? '';
                $data[$idxTrx]['acquirer_code'] = $row['acquirer_code'] ?? '';
                $data[$idxTrx]['interest'] = $row['interest'] ?? '';
                $data[$idxTrx]['total_amount'] = $row['total_amount'] ?? '';
                $data[$idxTrx]['transaction_id'] = $row['transaction_id'] ?? '';
                $data[$idxTrx]['response'] = $row['response'] ?? '';
                $data[$idxTrx]['status'] = $row['status'] ?? '';
                $data[$idxTrx]['status_name'] = $row['status_name'] ?? '';   
                $data[$idxTrx]['href_detail']  = AdminController::$currentIndex . '&configure=' . $this->name.'&viewDetailsTransaction&token=' .Tools::getAdminTokenLite('AdminModules')."&id_transaction=".$row['id_transaction'];    
                $idxTrx++;
            }
        } 

        $href_return = AdminController::$currentIndex . '&configure=' . $this->name.'&token=' .Tools::getAdminTokenLite('AdminModules');
        $href_detail = AdminController::$currentIndex . '&configure=' . $this->name.'&viewDetailsTransaction&token=' .Tools::getAdminTokenLite('AdminModules');
        $form_action = AdminController::$currentIndex . '&configure=' . $this->name.'&viewTransactions&token=' .Tools::getAdminTokenLite('AdminModules');
        $this->context->smarty->assign(
            array(
                'allYearOptions' => $years,
                'allMonthOptions' => $months,
                'txtOrden' => $txtOrden,
                'txtIdTrx' => $txtIdTrx,
                'href_return' => $href_return,
                'href_detail' => $href_detail,
                'form_action' => $form_action,
                'data' => $data

            )
        );

        return $this->display(__FILE__, 'views/templates/admin/transactionsGrid.tpl');
    }

    /* ===================== LINKS DE PAGO ===================== */

    /**
     * Procesa la creación de un link de pago desde el formulario del admin.
     * Devuelve el HTML de confirmación (con la URL para copiar/WhatsApp) o el error.
     */
    protected function processCreatePaymentLink(): string
    {
        $linkType = (Tools::getValue('paylink_type') === 'catalog')
            ? DatafastPaymentLink::TYPE_CATALOG
            : DatafastPaymentLink::TYPE_AMOUNT;
        $reference = trim((string) Tools::getValue('paylink_reference'));
        $description = trim((string) Tools::getValue('paylink_description'));
        $expiryDays = (int) Tools::getValue('paylink_expiry_days');
        if ($expiryDays <= 0) {
            $expiryDays = (int) Configuration::get('DATAFAST_PAYLINK_EXPIRY_DAYS');
        }
        if ($expiryDays <= 0) {
            $expiryDays = 7;
        }

        $data = [
            'reference' => $reference,
            'description' => $description,
            'link_type' => $linkType,
            'currency' => 'USD',
            'expires_at' => date('Y-m-d H:i:s', strtotime('+' . $expiryDays . ' days')),
        ];

        $error = '';

        if ($linkType === DatafastPaymentLink::TYPE_CATALOG) {
            $refs = json_decode((string) Tools::getValue('paylink_product_refs'), true);
            if (!is_array($refs) || count($refs) === 0) {
                $error = 'Debe agregar al menos un producto al link.';
            } else {
                $amounts = $this->computeCatalogAmounts($refs);
                if ($amounts['total'] <= 0) {
                    $error = 'El total de los productos seleccionados es 0.';
                } else {
                    $data['amount'] = $amounts['total'];
                    $data['amount_ivaimp'] = $amounts['ivaimp'];
                    $data['amount_iva0'] = $amounts['iva0'];
                    $data['amount_iva'] = $amounts['iva'];
                    $data['product_refs'] = json_encode($amounts['refs']);
                }
            }
        } else {
            $amount = (float) str_replace(',', '.', (string) Tools::getValue('paylink_amount'));
            if ($amount <= 0) {
                $error = 'Ingrese un monto válido mayor a 0.';
            } else {
                $taxMode = (Tools::getValue('paylink_tax_mode') === 'no_iva') ? 'no_iva' : 'iva';
                $breakdown = $this->computeIvaBreakdown($amount, $taxMode);
                $data['amount'] = round($amount, 2);
                $data['amount_ivaimp'] = $breakdown['ivaimp'];
                $data['amount_iva0'] = $breakdown['iva0'];
                $data['amount_iva'] = $breakdown['iva'];
            }
        }

        if ($error !== '') {
            return $this->displayError($error);
        }

        $token = DatafastPaymentLink::createLink($data);
        $url = $this->buildPaymentLinkPublicUrl($token);
        $waText = 'Paga tu compra' . ($reference !== '' ? ' (' . $reference . ')' : '')
            . ' por $' . number_format((float) $data['amount'], 2) . ': ' . $url;

        $this->context->smarty->assign([
            'created_url' => $url,
            'created_wa_url' => 'https://wa.me/?text=' . rawurlencode($waText),
            'created_amount' => number_format((float) $data['amount'], 2),
            'created_reference' => $reference,
        ]);

        return $this->display(__FILE__, 'views/templates/admin/paymentLinkCreated.tpl');
    }

    /**
     * Desglose de IVA a partir de un monto bruto.
     * @return array{iva0: float, ivaimp: float, iva: float}
     */
    protected function computeIvaBreakdown(float $total, string $taxMode): array
    {
        if ($taxMode === 'no_iva') {
            return ['iva0' => round($total, 2), 'ivaimp' => 0.0, 'iva' => 0.0];
        }
        $rate = (float) Configuration::get('DATAFAST_PAYLINK_IVA_RATE');
        if ($rate <= 0) {
            $rate = 0.15;
        }
        $base = round($total / (1 + $rate), 2);

        return ['iva0' => 0.0, 'ivaimp' => $base, 'iva' => round($total - $base, 2)];
    }

    /**
     * Calcula totales y desglose de IVA para un link basado en productos del catálogo.
     * @return array{total: float, ivaimp: float, iva0: float, iva: float, refs: array}
     */
    protected function computeCatalogAmounts(array $refs): array
    {
        $total = 0.0;
        $ivaimp = 0.0;
        $iva0 = 0.0;
        $ivaSum = 0.0;
        $clean = [];

        foreach ($refs as $ref) {
            $idProduct = (int) ($ref['id_product'] ?? 0);
            $qty = (int) ($ref['qty'] ?? 0);
            if ($idProduct <= 0 || $qty <= 0) {
                continue;
            }
            $priceWt = (float) Product::getPriceStatic($idProduct, true, 0, 6);
            $priceNet = (float) Product::getPriceStatic($idProduct, false, 0, 6);
            if ($priceWt <= 0) {
                continue;
            }
            $lineWt = $priceWt * $qty;
            $lineNet = $priceNet * $qty;
            $total += $lineWt;
            if ($priceWt > $priceNet + 0.00001) {
                $ivaimp += $lineNet;
                $ivaSum += ($lineWt - $lineNet);
            } else {
                $iva0 += $lineNet;
            }
            $clean[] = ['id_product' => $idProduct, 'qty' => $qty];
        }

        return [
            'total' => round($total, 2),
            'ivaimp' => round($ivaimp, 2),
            'iva0' => round($iva0, 2),
            'iva' => round($ivaSum, 2),
            'refs' => $clean,
        ];
    }

    protected function buildPaymentLinkPublicUrl(string $token): string
    {
        return $this->context->link->getModuleLink($this->name, 'paylink', ['t' => $token], true);
    }

    protected function paymentLinkStatusLabel(string $status): string
    {
        $map = [
            DatafastPaymentLink::STATUS_PENDING => 'Pendiente',
            DatafastPaymentLink::STATUS_PAID => 'Pagado',
            DatafastPaymentLink::STATUS_EXPIRED => 'Expirado',
            DatafastPaymentLink::STATUS_CANCELLED => 'Cancelado',
        ];

        return $map[$status] ?? $status;
    }

    private function getCatalogProductsForSelect(): array
    {
        $idLang = (int) $this->context->language->id;
        $rows = Product::getSimpleProducts($idLang);
        $out = [];
        if (is_array($rows)) {
            foreach ($rows as $r) {
                $out[] = ['id' => (int) $r['id_product'], 'name' => $r['name']];
            }
        }

        return $out;
    }

    protected function getPaymentLinksForm()
    {
        $ivaRate = (float) Configuration::get('DATAFAST_PAYLINK_IVA_RATE');
        if ($ivaRate <= 0) {
            $ivaRate = 0.15;
        }
        $expiryDefault = (int) Configuration::get('DATAFAST_PAYLINK_EXPIRY_DAYS');
        if ($expiryDefault <= 0) {
            $expiryDefault = 7;
        }

        $apiKey = trim((string) Configuration::get('DATAFAST_PAYLINK_API_KEY'));
        if ($apiKey === '') {
            $apiKey = trim((string) Configuration::getGlobalValue('DATAFAST_PAYLINK_API_KEY'));
        }
        if ($apiKey === '') {
            try {
                $rows = Db::getInstance()->executeS('SELECT `value` FROM `' . _DB_PREFIX_ . 'configuration` WHERE `name` = "DATAFAST_PAYLINK_API_KEY"');
                if (is_array($rows) && !empty($rows[0]['value'])) {
                    $apiKey = trim((string) $rows[0]['value']);
                }
            } catch (\Throwable $e) {
            }
        }
        if ($apiKey === '') {
            $apiKey = bin2hex(random_bytes(24));
            Configuration::updateGlobalValue('DATAFAST_PAYLINK_API_KEY', $apiKey);
            Configuration::updateValue('DATAFAST_PAYLINK_API_KEY', $apiKey);
        }

        $this->context->smarty->assign([
            'paylink_form_action' => AdminController::$currentIndex . '&configure=' . $this->name . '&token=' . Tools::getAdminTokenLite('AdminModules'),
            'paylink_products' => $this->getCatalogProductsForSelect(),
            'paylink_iva_rate_pct' => (int) round($ivaRate * 100),
            'paylink_expiry_default' => $expiryDefault,
            'paylink_api_key' => $apiKey,
            'paylink_api_url' => $this->context->link->getModuleLink($this->name, 'paylinkapi', [], true),
            'paylink_webhook_url' => (string) Configuration::get('DATAFAST_PAYLINK_WEBHOOK_URL'),
        ]);

        return $this->display(__FILE__, 'views/templates/admin/paymentLinks.tpl');
    }

    protected function getPaymentLinksList()
    {
        $links = DatafastPaymentLink::listLinks(200);
        $data = [];
        foreach ($links as $row) {
            $token = (string) $row['token'];
            $url = $this->buildPaymentLinkPublicUrl($token);
            $hrefOrder = '';
            if (!empty($row['id_order'])) {
                $hrefOrder = $this->context->link->getAdminLink('AdminOrders', true, [], ['id_order' => (int) $row['id_order'], 'vieworder' => 1]);
            }
            $data[] = [
                'created_at' => $row['created_at'],
                'reference' => $row['reference'],
                'amount' => number_format((float) $row['amount'], 2),
                'status' => $row['status'],
                'status_label' => $this->paymentLinkStatusLabel((string) $row['status']),
                'payer_email' => $row['payer_email'],
                'id_order' => $row['id_order'],
                'href_order' => $hrefOrder,
                'url' => $url,
                'wa_url' => 'https://wa.me/?text=' . rawurlencode('Paga tu compra: ' . $url),
                'expires_at' => $row['expires_at'],
                'is_pending' => ($row['status'] === DatafastPaymentLink::STATUS_PENDING),
                'cancel_url' => AdminController::$currentIndex . '&configure=' . $this->name . '&cancelPaymentLink&link_token=' . urlencode($token) . '&token=' . Tools::getAdminTokenLite('AdminModules'),
            ];
        }

        $this->context->smarty->assign(['paylinks' => $data]);

        return $this->display(__FILE__, 'views/templates/admin/paymentLinksGrid.tpl');
    }

    /**
     * Obtiene (o crea) el producto genérico virtual usado para materializar los
     * pedidos de links de "monto libre". Sin impuesto: el total de la orden se
     * fija al monto del link mediante SpecificPrice por carrito.
     */
    public function getOrCreateGenericProductId(): int
    {
        $id = (int) Configuration::get('DATAFAST_PAYLINK_GENERIC_PRODUCT');
        if ($id > 0) {
            $existing = new Product($id);
            if (Validate::isLoadedObject($existing)) {
                return $id;
            }
        }

        $homeCategory = (int) Configuration::get('PS_HOME_CATEGORY');
        $languages = Language::getLanguages(false);

        $product = new Product();
        foreach ($languages as $lang) {
            $product->name[(int) $lang['id_lang']] = 'Venta por Link de Pago (Datafast)';
            $product->link_rewrite[(int) $lang['id_lang']] = 'venta-link-datafast';
        }
        $product->price = 0;
        $product->id_tax_rules_group = 0;
        $product->active = 1;
        $product->visibility = 'none';
        $product->available_for_order = 1;
        $product->show_price = 0;
        $product->is_virtual = 1;
        $product->indexed = 0;
        $product->id_category_default = $homeCategory;
        $product->minimal_quantity = 1;
        $product->add();

        if ($product->id) {
            $product->addToCategories([$homeCategory]);
            // Producto virtual orderable: permitir pedidos y stock holgado (sin control real).
            StockAvailable::setProductOutOfStock((int) $product->id, 1);
            StockAvailable::setQuantity((int) $product->id, 0, 999999);
            Configuration::updateValue('DATAFAST_PAYLINK_GENERIC_PRODUCT', (int) $product->id);

            return (int) $product->id;
        }

        return 0;
    }

    public function hookPaymentReturn($params)
    {
        try {
            if ($this->active == false || !isset($params['order']) || !Validate::isLoadedObject($params['order'])) {
                return '';
            }

            $order = $params['order'];

            // Default values para evitar ErrorException en Smarty strict mode
            $templateVars = array(
                'this_path' => $this->getPath(),
                'status' => 'error',
                'shop_name' => $this->context->shop->name,
                'datafastBrand' => '',
                'datafastAmount' => '',
                'datafastAuth' => '',
                'datafastCardHolder' => '',
                'datafastExtendedDescripcion' => '',
                'message' => '',
            );

            $currentState = $order->getCurrentOrderState();
            if ($currentState && $currentState->id != Configuration::get('PS_OS_ERROR')) {
                $cookie = Context::getContext()->cookie;
                $datafastBrand = isset($cookie->datafastBrand) ? $cookie->datafastBrand : '';
                $datafastAmount = isset($cookie->datafastAmount) ? $cookie->datafastAmount : '';
                $datafastAuth = isset($cookie->datafastAuth) ? $cookie->datafastAuth : '';
                $datafastCardHolder = isset($cookie->datafastCardHolder) ? $cookie->datafastCardHolder : '';
                $datafastExtendedDescripcion = isset($cookie->datafastExtendedDescripcion) ? $cookie->datafastExtendedDescripcion : '';

                $status_map = array(
                    (int) Configuration::get('PS_OS_PAYMENT') => 'ok',
                    (int) Configuration::get('PS_OS_OUTOFSTOCK') => 'ok',
                    (int) Configuration::get('PS_OS_OUTOFSTOCK_PAID') => 'ok',
                    (int) Configuration::get('PS_OS_CANCELED') => 'cancel',
                );

                $status = isset($status_map[$order->getCurrentState()]) ? $status_map[$order->getCurrentState()] : 'ok';

                $templateVars['status'] = $status;
                $templateVars['datafastBrand'] = $datafastBrand;
                $templateVars['datafastAmount'] = $datafastAmount;
                $templateVars['datafastAuth'] = $datafastAuth;
                $templateVars['datafastCardHolder'] = $datafastCardHolder;
                $templateVars['datafastExtendedDescripcion'] = $datafastExtendedDescripcion;
                $templateVars['message'] = $datafastExtendedDescripcion;
            }

            $this->context->smarty->assign($templateVars);

            return $this->fetch('module:datafast/views/templates/hook/confirmation.tpl');
        } catch (\Throwable $e) {
            PrestaShopLogger::addLog('[Datafast] hookPaymentReturn error: ' . $e->getMessage(), 3);

            return '';
        }
    }

    public function hookActionOrderStatusUpdate($params)
    {
        // Hook registrado por compatibilidad de ciclo de orden; reservado para sincronizaciones futuras.
    }

   
    public function getInstallments()
    {
        $dbquery = new DbQuery();
        $dbquery->select('i.id_installment AS id_installment
                        , i.name AS name
                        , i.installments AS installments
                        , t.name AS id_termtype');
        $dbquery->from( 'datafast_installments', 'i');
        $dbquery->leftJoin('datafast_termtype', 't', 'i.id_termtype = t.id');
        $dbquery->where("i.deleted  = 0 ");

        $customers = Db::getInstance(_PS_USE_SQL_SLAVE_)->executeS($dbquery->build());
  
        return $customers;
    }

    public function getTransactions($id_transaction = 0 ,$year = 0, $month = 0,$orden = '',$id_trx = '')
    {
        $dbquery = new DbQuery();
        $dbquery->select('trx.id                        AS id_transaction
                        , trx.cart_id                   AS cart_id
                        , trx.customer_id               AS customer_id
                        , trx.updated_at                AS updated_at
                        , trx.checkout_id               AS checkout_id
                        , trx.merchant_Transactionid    AS merchantTransactionid
                        , trx.amount                    AS amount
                        , trx.result_code               AS result_code
                        , trx.result_description        AS result_description
                        , trx.extended_description      AS extended_description
                        , trx.auth_code                 AS auth_code
                        , trx.batch_no                  AS batch_no
                        , trx.reference_no              AS reference_no
                        , trx.acquirer_code             AS acquirer_code
                        , trx.interest                  AS interest
                        , trx.total_amount              AS total_amount
                        , trx.transaction_id            AS transaction_id
                        , trx.payment_type              AS payment_type
                        , trx.response                  AS response
                        , trx.acquirer_response         AS acquirer_response
                        , trx.status                    AS status
                        , CASE trx.status   WHEN 0 THEN     \'No Valido\'
                                            WHEN 1 THEN     \'Procesado\'
                                            WHEN 2 THEN     \'Reversado\'
                         END                            AS status_name  
                        , trx.request_json              AS request_json
                        , trx.response_json             AS response_json');
        $dbquery->from( 'datafast_transactions', 'trx');

       if  ($id_transaction > 0 )
       {
            $dbquery->where("trx.id = " . (int)$id_transaction);
       }

       if  ($year > 0 )
       {
            $dbquery->where("YEAR(timestamp) = " . (int)$year);
       }
       if  ($month > 0 )
       {
            $dbquery->where("MONTH(timestamp) = " . (int)$month);
       }
       if  ($orden != '' )
       {
            $dbquery->where("trx.cart_id = '" . pSQL($orden) . "'");
       }
       if  ($id_trx != '' )
       {
            $dbquery->where("trx.transaction_id = '" . pSQL($id_trx) . "'");
       }

        $transactions = Db::getInstance(_PS_USE_SQL_SLAVE_)->executeS($dbquery->build());
  
        return $transactions;
    }

    public function paginateSubscribers($subscribers, $page = 1, $pagination = 50)
    {
        if (count($subscribers) > $pagination) {
            $subscribers = array_slice($subscribers, $pagination * ($page - 1), $pagination);
        }

        return $subscribers;
    }
    
    private function getConfig($key)
    {
        return Configuration::get($key);
    }

    private function getPath()
    {
        return 'modules/datafast';
    }

    public function hookPaymentOptions($params)
    {
        try {
            if (!$this->active || !$this->checkCurrency($this->context->cart)) {
                return [];
            }

            $cart = $this->context->cart;
            if (!$cart || !$cart->id || (float) $cart->getOrderTotal(true, Cart::BOTH) <= 0) {
                return [];
            }

            DatafastCardWallet::ensureSchema();

            $isLogged = $this->context->customer && $this->context->customer->isLogged();
            $customerId = $isLogged ? (int) $this->context->customer->id : 0;
            $tokenizationEnabled = $isLogged && ((string) Configuration::get('DATAFAST_CUSTOMERTOKEN', null) === '1');

            $savedCards = $isLogged ? DatafastCardWallet::getCustomerCardsForUi($customerId) : [];
            $defaultPayer = $this->extractDefaultPayerFromContext();
            $defaultValidation = PayerNormalizer::validatePayerPayload($defaultPayer);
            $shippingInfo = $this->extractShippingInfoFromCart($cart);

            $initialMode = 'account';
            if (count($savedCards) > 0) {
                $initialMode = 'saved_card';
            }

            $style = (Configuration::get('DATAFAST_STYLE', null) == '1') ? 'card' : 'plain';
            $requirecvv = (Configuration::get('DATAFAST_CVV', null) == '1') ? 'true' : 'false';

            $arr = [];
            $defaultTermType = '00';
            $defaultInstallments = '0';
            $corrienteCode = '00|0';
            $termtypes = datafastInstallments::getsInstallmentsTermTypeConfiguration();
            if ($termtypes) {
                $i = 0;
                foreach ($termtypes as $row) {
                    $arr[$i]['name'] = $row['name'];
                    $arr[$i]['code'] = $row['code'];
                    if ($i === 0) {
                        $defaultTermType = $row['codeTermType'];
                        $defaultInstallments = $row['installments'];
                    }
                    if ((string) $row['codeTermType'] === '00') {
                        $corrienteCode = (string) $row['code'];
                    }
                    ++$i;
                }
            }

            $ajaxCheckoutUrl = $this->context->link->getModuleLink($this->name, 'ajaxcheckout', [], true);
            $ajaxDeleteCardUrl = $this->context->link->getModuleLink($this->name, 'ajaxcall', [], true);
            $fallbackAction = $this->context->link->getModuleLink($this->name, 'result', [], true);
            $issuingCountries = PayerNormalizer::getCardIssuingCountries((int) $this->context->language->id);

            $this->smarty->assign([
                'action' => $fallbackAction,
                'ajaxCheckoutUrl' => $ajaxCheckoutUrl,
                'ajaxDeleteCardUrl' => $ajaxDeleteCardUrl,
                'datafastCsrfToken' => Tools::getToken(false),
                'customertoken' => $tokenizationEnabled ? '1' : '0',
                'isCustomerLogged' => $isLogged,
                'savedCards' => $savedCards,
                'savedCardsJson' => json_encode($savedCards, JSON_UNESCAPED_UNICODE) ?: '[]',
                'initialPayerMode' => $initialMode,
                'defaultPayer' => $defaultPayer,
                'defaultPayerJson' => json_encode($defaultPayer, JSON_UNESCAPED_UNICODE) ?: '{}',
                'defaultPayerValid' => $defaultValidation['valid'],
                'defaultPayerFirstError' => $defaultValidation['first_error'],
                'shippingSummary' => $shippingInfo['summary'],
                'issuingCountries' => $issuingCountries,
                'style' => $style,
                'requirecvv' => $requirecvv,
                'termtypes' => $arr,
                'defaultTermType' => $defaultTermType,
                'defaultInstallments' => $defaultInstallments,
                'corrienteOptionCode' => $corrienteCode,
                'orderTotalFormatted' => number_format((float) $cart->getOrderTotal(true, Cart::BOTH), 2, '.', ''),
            ]);

            $setAdditionalInformation = $this->fetch('module:datafast/views/templates/hook/datafastPayment.tpl');

            $newOption = new PaymentOption();
            $newOption->setModuleName($this->name)
                ->setCallToActionText($this->trans('Tarjeta de crédito o débito (Datafast)', [], 'Modules.Datafast.Shop'))
                ->setAction($fallbackAction)
                ->setAdditionalInformation($setAdditionalInformation);

            return [$newOption];
        } catch (\Throwable $e) {
            PrestaShopLogger::addLog('[Datafast] hookPaymentOptions error: ' . $e->getMessage(), 3);

            return [];
        }
    }

    /**
     * @return DatafastRequest
     */
    public function getDatafastRequest(): DatafastRequest
    {
        $config = new Config();
        $data = [];
        $data['DATAFAST_DEV'] = Configuration::get('DATAFAST_DEV', null);
        $data['DATAFAST_BEARER_TOKEN'] = Configuration::get('DATAFAST_BEARER_TOKEN', null);
        $data['DATAFAST_ENTITY_ID'] = Configuration::get('DATAFAST_ENTITY_ID', null);
        $data['DATAFAST_MID'] = Configuration::get('DATAFAST_MID', null);
        $data['DATAFAST_TID'] = Configuration::get('DATAFAST_TID', null);
        $data['DATAFAST_RISK'] = Configuration::get('DATAFAST_RISK', null);
        $data['DATAFAST_PROVEEDOR'] = Configuration::get('DATAFAST_PROVEEDOR', null);
        $data['DATAFAST_ECI'] = Configuration::get('DATAFAST_ECI', null);
        $data['DATAFAST_PREFIJOTRX'] = Configuration::get('DATAFAST_PREFIJOTRX', null);
        $data['DATAFAST_CUSTOMERTOKEN'] = Configuration::get('DATAFAST_CUSTOMERTOKEN', null);
        $data['DATAFAST_STYLE'] = Configuration::get('DATAFAST_STYLE', null);
        $data['DATAFAST_CVV'] = Configuration::get('DATAFAST_CVV', null);
        $data['DATAFAST_PRODULR'] = Configuration::get('DATAFAST_PRODULR', null);
        $data['DATAFAST_DEVURL'] = Configuration::get('DATAFAST_DEVURL', null);

        return $config->getDatafastRequest($data);
    }

    /**
     * @return ProductInfo[]
     */
    public function getCartProductInfo(?Cart $cart = null): array
    {
        $targetCart = $cart ?? $this->context->cart;
        $products = $targetCart ? $targetCart->getProducts() : [];

        $productList = [];
        if (is_array($products)) {
            foreach ($products as $product) {
                $productList[] = new ProductInfo(
                    (string) ($product['name'] ?? 'Producto'),
                    (string) ($product['description_short'] ?? ''),
                    (float) ($product['price_wt'] ?? 0),
                    (int) ($product['quantity'] ?? 1)
                );
            }
        }

        return $productList;
    }

    private function getProductInfo(): array
    {
        return $this->getCartProductInfo($this->context->cart);
    }

    public function getCustomerRegistrations()
    {
        $dbquery = new DbQuery();
        $dbquery->select('dct.token AS token');
        $dbquery->from('datafast_customertoken', 'dct');
        $dbquery->where("dct.customer_id = '" . (int) $this->context->customer->id . "'");
        $dbquery->where("dct.status = '1'");
        $dbquery->where("dct.token <> ''");

        return Db::getInstance(_PS_USE_SQL_SLAVE_)->executeS($dbquery->build());
    }

    /**
     * Extrae únicamente la información de ENTREGA del carrito de PrestaShop (shipping.*),
     * separada por completo de los datos del titular de la tarjeta.
     *
     * @return array{street: string, city: string, country_iso: string, postcode: string, summary: string}
     */
    public function extractShippingInfoFromCart(?Cart $cart = null): array
    {
        $targetCart = $cart ?? $this->context->cart;
        if (!$targetCart) {
            return [
                'street' => 'Entrega registrada',
                'city' => 'Quito',
                'country_iso' => 'EC',
                'postcode' => '000000',
                'summary' => 'Según datos del pedido',
            ];
        }

        $delivery = $targetCart->id_address_delivery ? new Address((int) $targetCart->id_address_delivery) : null;
        $invoice = $targetCart->id_address_invoice ? new Address((int) $targetCart->id_address_invoice) : null;

        if ($targetCart->isVirtualCart() || !$delivery || !Validate::isLoadedObject($delivery)) {
            $countryIso = ($invoice && Validate::isLoadedObject($invoice))
                ? (Country::getIsoById((int) $invoice->id_country) ?: 'EC')
                : 'EC';
            $city = ($invoice && Validate::isLoadedObject($invoice) && trim((string) $invoice->city) !== '')
                ? trim((string) $invoice->city)
                : 'Quito';

            return [
                'street' => PayerNormalizer::normalizeStreet('Entrega digital sin envio fisico'),
                'city' => PayerNormalizer::normalizeCity($city, $countryIso),
                'country_iso' => PayerNormalizer::normalizeCountryIso($countryIso),
                'postcode' => '000000',
                'summary' => 'Producto virtual / entrega digital',
            ];
        }

        $countryIso = PayerNormalizer::normalizeCountryIso((string) Country::getIsoById((int) $delivery->id_country), 'EC');
        $rawStreet = trim(((string) $delivery->address1) . ' ' . ((string) $delivery->address2));
        $rawCity = trim((string) $delivery->city);
        $recipient = trim(((string) $delivery->firstname) . ' ' . ((string) $delivery->lastname));

        $summaryParts = array_filter([
            $recipient,
            $rawStreet,
            $rawCity !== '' ? ($rawCity . ' (' . $countryIso . ')') : $countryIso,
        ]);

        return [
            'street' => PayerNormalizer::normalizeStreet($rawStreet, 'Direccion de entrega'),
            'city' => PayerNormalizer::normalizeCity($rawCity, $countryIso),
            'country_iso' => $countryIso,
            'postcode' => PayerNormalizer::normalizePostcode((string) $delivery->postcode),
            'summary' => implode(' — ', $summaryParts),
        ];
    }

    /**
     * Construye los datos iniciales sugeridos para la pestaña "Mi tarjeta" leyendo
     * con respaldos completos (`dni` -> `vat_number`, `phone_mobile` -> `phone`).
     *
     * @return array<string, string>
     */
    public function extractDefaultPayerFromContext(): array
    {
        $cart = $this->context->cart;
        $customer = $this->context->customer;

        $invoice = ($cart && $cart->id_address_invoice) ? new Address((int) $cart->id_address_invoice) : null;
        $delivery = ($cart && $cart->id_address_delivery) ? new Address((int) $cart->id_address_delivery) : null;

        $invValid = $invoice && Validate::isLoadedObject($invoice);
        $delValid = $delivery && Validate::isLoadedObject($delivery);
        $custValid = $customer && Validate::isLoadedObject($customer);

        $givenName = trim((string) (
            ($invValid && $invoice->firstname !== '' ? $invoice->firstname : null)
            ?? ($custValid && $customer->firstname !== '' ? $customer->firstname : null)
            ?? ($delValid ? $delivery->firstname : '')
        ));

        $surname = trim((string) (
            ($invValid && $invoice->lastname !== '' ? $invoice->lastname : null)
            ?? ($custValid && $customer->lastname !== '' ? $customer->lastname : null)
            ?? ($delValid ? $delivery->lastname : '')
        ));

        $docCandidates = [
            $invValid ? trim((string) $invoice->dni) : '',
            $invValid ? trim((string) $invoice->vat_number) : '',
            $delValid ? trim((string) $delivery->dni) : '',
            $delValid ? trim((string) $delivery->vat_number) : '',
            ($custValid && isset($customer->siret)) ? trim((string) $customer->siret) : '',
        ];
        $docId = '';
        foreach ($docCandidates as $cand) {
            if ($cand !== '') {
                $docId = $cand;
                break;
            }
        }

        $phoneCandidates = [
            $invValid ? trim((string) $invoice->phone_mobile) : '',
            $invValid ? trim((string) $invoice->phone) : '',
            $delValid ? trim((string) $delivery->phone_mobile) : '',
            $delValid ? trim((string) $delivery->phone) : '',
        ];
        $phone = '';
        foreach ($phoneCandidates as $cand) {
            if ($cand !== '') {
                $phone = $cand;
                break;
            }
        }

        $email = $custValid ? trim((string) $customer->email) : '';

        $countryIso = 'EC';
        if ($invValid && (int) $invoice->id_country > 0) {
            $iso = Country::getIsoById((int) $invoice->id_country);
            if (!empty($iso)) {
                $countryIso = PayerNormalizer::normalizeCountryIso((string) $iso, 'EC');
            }
        } elseif ($delValid && (int) $delivery->id_country > 0) {
            $iso = Country::getIsoById((int) $delivery->id_country);
            if (!empty($iso)) {
                $countryIso = PayerNormalizer::normalizeCountryIso((string) $iso, 'EC');
            }
        }

        $city = trim((string) (
            ($invValid && $invoice->city !== '' ? $invoice->city : null)
            ?? ($delValid ? $delivery->city : '')
        ));

        $street = trim((string) (
            ($invValid && $invoice->address1 !== '' ? ($invoice->address1 . ' ' . $invoice->address2) : null)
            ?? ($delValid ? ($delivery->address1 . ' ' . $delivery->address2) : '')
        ));

        $postcode = trim((string) (
            ($invValid && $invoice->postcode !== '' ? $invoice->postcode : null)
            ?? ($delValid && $delivery->postcode !== '' ? $delivery->postcode : '000000')
        ));

        $docType = ($countryIso !== 'EC' || preg_match('/[A-Za-z]/', $docId))
            ? PayerNormalizer::DOC_TYPE_PASSPORT
            : PayerNormalizer::DOC_TYPE_IDCARD;

        return [
            'given_name' => $givenName,
            'surname' => $surname,
            'billing_country' => $countryIso,
            'doc_type' => $docType,
            'doc_id' => $docId,
            'email' => $email,
            'phone' => $phone,
            'billing_city' => $city,
            'billing_street' => $street,
            'billing_postcode' => $postcode !== '' ? $postcode : '000000',
        ];
    }

    /**
     * @return CartInfo
     */
    private function getCartInfo(): CartInfo
    {
        $cart = $this->context->cart;
        $cart_id = $cart->id;

        return new CartInfo($cart_id);
    }

    /**
     * @return Amount
     */
    public function getCartAmount(?Cart $cart = null): Amount
    {
        $this->context->cart = $cart ?? $this->context->cart;

        return $this->getAmount();
    }

    /**
     * @return Amount
     */
    protected function getAmount(): Amount
    {
        $cart = $this->context->cart; 
        $amount = new Amount();
        
        //total a pagar por la orde
        $totalOrder = $cart->getOrderTotal(true, Cart::BOTH); 
        $amount->setTotal($totalOrder);
        
        //calculo de subtotales sin iva y sin descuento
        $subtotalIVA = 0.0;
        $subtotalIVA0 = 0.0;  
        foreach ($cart->getProducts() as $product) 
        {
            if ($product['rate'] > 0) 
                $subtotalIVA += $product['total'];   
            else 
                $subtotalIVA0 += $product['total'];  
        }    

        //obtener descuento sin iva 
        $total_discounts = $cart->getOrderTotal(false, Cart::ONLY_DISCOUNTS);

        //calculo de valores por envio
        $envio_subtotal= Context::getContext()->cart->getTotalShippingCost(null, false);
        $envio_total=   Context::getContext()->cart->getTotalShippingCost(); 
        $envio_imp = 0;
        $envio_sinimp = 0;
        if ($envio_subtotal  == $envio_total) 
            $envio_sinimp =  $envio_subtotal; 
        else 
            $envio_imp =  $envio_subtotal; 
        
        //obtener razon del descuento con respecto a los subtotales
        $subtotalSum = $subtotalIVA0 + $subtotalIVA;
        $razon = ($subtotalSum > 0) ? $total_discounts / $subtotalSum : 0;  

        //Calculo de descuentos a los subtotales sin envio
        $descuentoIVA = $subtotalIVA * $razon;
        $descuentoIVA0 = $subtotalIVA0 * $razon;   

        //calulo de subtotales quitadoles el descuendo y agregando el valor del envio hasta este punto porque los descuentos
        //no aplican en los envios.
        $subtotalIVA = $subtotalIVA - $descuentoIVA + $envio_imp;
        $subtotalIVA0 = $subtotalIVA0 - $descuentoIVA0 + $envio_sinimp;

        //agrego valores fromateados
        $amount->setSubtotalIVA(round($subtotalIVA,2));
        $amount->setSubtotalIVA0(round($subtotalIVA0,2));  
         
        return $amount;
    }

    public function checkCurrency($cart)
    {
        $currency_order = new Currency((int)($cart->id_currency));
        $currencies_module = $this->getCurrency((int)$cart->id_currency);

        if (is_array($currencies_module)) {
            foreach ($currencies_module as $currency_module) {
                if ($currency_order->id == $currency_module['id_currency']) {
                    return true;
                }
            }
        }
        return false;
    }

    public function hookDisplayHeader($params)
    {
    }

    function searchTransactionByPaymentId($data)
    {
        if (!isset($data)) {
            return false;
        }
        $config = [];
        $config['DATAFAST_DEV']=Configuration::get('DATAFAST_DEV', null);
        $config['DATAFAST_BEARER_TOKEN']=Configuration::get('DATAFAST_BEARER_TOKEN', null);
        $config['DATAFAST_ENTITY_ID']=Configuration::get('DATAFAST_ENTITY_ID', null);
        $config['DATAFAST_PRODULR']=Configuration::get('DATAFAST_PRODULR', null);
        $config['DATAFAST_DEVURL']=Configuration::get('DATAFAST_DEVURL', null);

        $url = '';
	    if ($config['DATAFAST_DEV']) {
            if(($config['DATAFAST_DEVURL'] ?? '') == '2') {
                $url = Environment::TEST2;
            } else {
                $url = Environment::TEST;
            }
            $verifyPeer = false;
        } else {
            if(($config['DATAFAST_PRODULR'] ?? '') == '2') {
                $url = Environment::PRODUCTION2;
            } else {
                $url = Environment::PRODUCTION;
            }
            $verifyPeer = true;
        }
        $url = $url."query/".$data;  
        $url .= "?entityId=".$config['DATAFAST_ENTITY_ID']; 
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_HTTPHEADER, array('Authorization: Bearer '.$config['DATAFAST_BEARER_TOKEN']));
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'GET');  
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, $verifyPeer); // this should be set to true in production
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        $responseData = curl_exec($ch); 
        if (curl_errno($ch)) {
          return curl_error($ch);
        }
        curl_close($ch);
        return  json_decode($responseData,true);
    }
}



