<?php

/**
 * @author    Iulian Ceapa <dev@webspecto.com>
 * @copyright © 2023-2026 WebSpecto.
 * @license   AFL-3.0
 * @link      https://www.webspecto.com/plugins/ps_syncamo
 * @version   0.1-beta
 */

use AmoCRM\Client\AmoCRMApiClient;
use AmoCRM\Collections\CustomFieldsValuesCollection;
use AmoCRM\Collections\LinksCollection;
use AmoCRM\Collections\NotesCollection;
use AmoCRM\Collections\TagsCollection;
use AmoCRM\Exceptions\AmoCRMApiException;
use AmoCRM\Helpers\EntityTypesInterface;
use AmoCRM\Models\ContactModel;
use AmoCRM\Models\CustomFieldsValues\MultitextCustomFieldValuesModel;
use AmoCRM\Models\CustomFieldsValues\ValueCollections\MultitextCustomFieldValueCollection;
use AmoCRM\Models\CustomFieldsValues\ValueModels\MultitextCustomFieldValueModel;
use AmoCRM\Models\LeadModel;
use AmoCRM\Models\NoteType\CommonNote;
use AmoCRM\Models\TagModel;
use League\OAuth2\Client\Token\AccessToken;
use League\OAuth2\Client\Token\AccessTokenInterface;
use Symfony\Component\Dotenv\Dotenv;

defined('_PS_VERSION_') or die('Access denied');

class PS_SyncAmo extends Module
{
    protected $_html = '';

    private static $fileAuth = __DIR__ . '/secret/auth.env';
    private static $fileAuthToken = __DIR__ . '/secret/auth_token.json';

    private static ?AmoCRMApiClient $apiClient = null;

    public function __construct()
    {
        $this->name = 'ps_syncamo';
        $this->tab = 'analytics_stats';
        $this->version = '0.1-beta';
        $this->author = 'Iulian Ceapa';
        $this->need_instance = 1;
        $this->bootstrap = true;

        parent::__construct();

        $this->displayName = $this->l('AmoCRM | Kommo Integration');
        $this->description = $this->l('Connects PrestaShop with AmoCRM | Kommo for data synchronization.');
        $this->confirmUninstall = $this->l('Are you sure you want to uninstall?');
    }

    public function install()
    {
        return parent::install() &&
            $this->registerHook('displayBackOfficeHeader') &&
            $this->registerHook('actionValidateOrder');
    }

    public function uninstall()
    {
        Configuration::deleteByName('PS_SYNCAMO_PIPELINE') &&
        Configuration::deleteByName('PS_SYNCAMO_STATUS') &&
        Configuration::deleteByName('PS_SYNCAMO_USER_RESPONSIBLE') &&
        Configuration::deleteByName('PS_SYNCAMO_TAGS');

        if (file_exists(self::$fileAuthToken)) {
            unlink(self::$fileAuthToken);
        }

        if (file_exists(self::$fileAuth)) {
            unlink(self::$fileAuth);
        }

        return parent::uninstall();
    }

    public function getContent()
    {
        $client_redirect_uri = $this->context->link->getBaseLink() . 'modules/' . $this->name . '/oauth2_amocrm.php';

        // Autentificare
        if (Tools::isSubmit('submitSettingsAuth')) {
            $client_base_domain = (string) Tools::getValue('client_base_domain');
            $client_secret = (string) Tools::getValue('client_secret');
            $client_id = (string) Tools::getValue('client_id');

            if ($client_base_domain && $client_secret && $client_id) {
                $file_conf = 'CLIENT_BASE_DOMAIN="' . $client_base_domain . '"' . PHP_EOL;
                $file_conf .= 'CLIENT_SECRET="' . $client_secret . '"' . PHP_EOL;
                $file_conf .= 'CLIENT_ID="' . $client_id . '"' . PHP_EOL;
                $file_conf .= 'CLIENT_REDIRECT_URI="' . $client_redirect_uri . '"';
                file_put_contents(self::$fileAuth, $file_conf);

                $this->_html .= $this->displayConfirmation($this->l('Form settings have been saved.'));
            }
        }

        // Setare pipeline, status, user, tags
        if (Tools::isSubmit('submitSettingsCrm')) {
            Configuration::updateValue('PS_SYNCAMO_PIPELINE', (int) Tools::getValue('pipeline'));
            Configuration::updateValue('PS_SYNCAMO_STATUS', (int) Tools::getValue('status'));
            Configuration::updateValue('PS_SYNCAMO_USER_RESPONSIBLE', (int) Tools::getValue('user_responsible'));
            Configuration::updateValue('PS_SYNCAMO_TAGS', (string) Tools::getValue('tags'));

            $this->_html .= $this->displayConfirmation($this->l('Form settings have been saved.'));
        }

        $file_auth = file_exists(self::$fileAuth) ? true : false;
        $file_auth_token = file_exists(self::$fileAuthToken) ? true : false;

        if ($file_auth === true) {
            $dotenv = new Dotenv(false);
            $dotenv->load(self::$fileAuth);
        }

        if ($file_auth === false || $file_auth_token === false) {
            // Link către pagina de autentificare
            $this->context->smarty->assign(['oauth_url' => $client_redirect_uri]);

            $this->_html .= $this->display(__FILE__, 'views/templates/admin/config.tpl');
            $this->_html .= $this->renderFormAuth();
        }

        if ($file_auth === true) {
            if ($file_auth_token === false) {
                $this->_html .= $this->display(__FILE__, 'views/templates/admin/oauth.tpl');
            } else {
                $this->_html .= $this->renderFormCrm();
            }
        }

        return $this->_html;
    }

    protected function renderFormAuth()
    {
        $helper = new HelperForm();

        $helper->table = $this->table;
        $helper->module = $this;
        $helper->identifier = $this->identifier;
        $helper->name_controller = $this->name;
        $helper->token = Tools::getAdminTokenLite('AdminModules');
        $helper->currentIndex = $this->context->link->getAdminLink('AdminModules', false, [], ['configure' => $this->name]);
        $helper->submit_action = 'submitSettingsAuth';

        $helper->default_form_language = (int)Configuration::get('PS_LANG_DEFAULT');

        $helper->fields_value = [
            'client_base_domain' => isset($_ENV['CLIENT_BASE_DOMAIN']) ? $_ENV['CLIENT_BASE_DOMAIN'] : '',
            'client_secret' => isset($_ENV['CLIENT_SECRET']) ? $_ENV['CLIENT_SECRET'] : '',
            'client_id' => isset($_ENV['CLIENT_ID']) ? $_ENV['CLIENT_ID'] : ''
        ];

        return $helper->generateForm([$this->getConfigFormAuth()]);
    }

    protected function renderFormCrm()
    {
        $helper = new HelperForm();

        $helper->table = $this->table;
        $helper->module = $this;
        $helper->identifier = $this->identifier;
        $helper->name_controller = $this->name;
        $helper->token = Tools::getAdminTokenLite('AdminModules');
        $helper->currentIndex = $this->context->link->getAdminLink('AdminModules', false, [], ['configure' => $this->name]);
        $helper->submit_action = 'submitSettingsCrm';

        $helper->default_form_language = (int)Configuration::get('PS_LANG_DEFAULT');

        $helper->fields_value = [
            'pipeline' => Configuration::get('PS_SYNCAMO_PIPELINE'),
            'status' => Configuration::get('PS_SYNCAMO_STATUS'),
            'user_responsible' => Configuration::get('PS_SYNCAMO_USER_RESPONSIBLE'),
            'tags' => Configuration::get('PS_SYNCAMO_TAGS')
        ];

        return $helper->generateForm([$this->getConfigFormCrm()]);
    }

    protected function getConfigFormAuth()
    {
        return [
            'form' => [
                'legend' => [
                    'title' => $this->l('API Settings'),
                    'icon' => 'icon-cogs'
                ],
                'input' => [
                    [
                        'type' => 'select',
                        'label' => $this->l('Client Base Domain'),
                        'name' => 'client_base_domain',
                        'required' => true,
                        'class' => 'form-control',
                        'options' => [
                            'query' => [
                                [
                                    'id_option' => 'www.amocrm.ru',
                                    'name' => 'www.amocrm.ru',
                                ],
                                [
                                    'id_option' => 'www.kommo.com',
                                    'name' => 'www.kommo.com',
                                ]
                            ],
                            'id' => 'id_option',
                            'name' => 'name'
                        ]
                    ],
                    [
                        'type' => 'text',
                        'label' => $this->l('Client Secret'),
                        'name' => 'client_secret',
                        'required' => true,
                        'class' => 'form-control',
                    ],
                    [
                        'type' => 'text',
                        'label' => $this->l('Client ID'),
                        'name' => 'client_id',
                        'required' => true,
                        'class' => 'form-control',
                    ]
                ],
                'submit' => [
                    'title' => $this->l('Save')
                ]
            ]
        ];
    }

    protected function getConfigFormCrm()
    {
        $pipelines_collection = $this->amoGetPipelines() ?? [];
        $users_collection = $this->amoGetUsers() ?? [];

        $pipelines_options = [];
        $statuses_options = [];
        $users_options = [];

        foreach ($pipelines_collection as $pipeline) {
            $pipelines_options[] = [
                'id_option' => $pipeline->getId(),
                'name' => $pipeline->getName()
            ];

            foreach ($pipeline->getStatuses() as $status) {
                $statuses_options[] = [
                    'id_option' => $status->getId(),
                    'name' => $status->getName() . ' - [' . $pipeline->getName() . ']'
                ];
            }
        }

        foreach ($users_collection as $user) {
            $users_options[] = [
                'id_option' => $user->getId(),
                'name' => $user->getName()
            ];
        }

        return [
            'form' => [
                'legend' => [
                    'title' => $this->l('CRM Settings'),
                    'icon' => 'icon-random'
                ],
                'input' => [
                    [
                        'type' => 'select',
                        'label' => $this->l('Pipeline Id'),
                        'name' => 'pipeline',
                        'required' => true,
                        'class' => 'form-control',
                        'desc' => 'The "Pipeline" field indicates in which funnel the leads will end up in the CRM system.',
                        'options' => [
                            'query' => $pipelines_options,
                            'id' => 'id_option',
                            'name' => 'name'
                        ]
                    ],
                    [
                        'type' => 'select',
                        'label' => $this->l('Status Id'),
                        'name' => 'status',
                        'required' => true,
                        'class' => 'form-control',
                        'desc' => 'The "Status" field indicates the stage the lead will reach.',
                        'options' => [
                            'query' => $statuses_options,
                            'id' => 'id_option',
                            'name' => 'name',
                        ]
                    ],
                    [
                        'type' => 'select',
                        'label' => $this->l('User responsible Id'),
                        'name' => 'user_responsible',
                        'required' => true,
                        'class' => 'form-control',
                        'desc' => 'Person responsible for lead processing.',
                        'options' => [
                            'query' => $users_options,
                            'id' => 'id_option',
                            'name' => 'name'
                        ]
                    ],
                    [
                        'type' => 'text',
                        'label' => $this->l('Tags'),
                        'name' => 'tags',
                        'class' => 'form-control',
                        'desc' => 'If you need to specify multiple tags, use a comma.'
                    ]
                ],
                'submit' => [
                    'title' => $this->l('Save')
                ]
            ]
        ];
    }

    public function hookDisplayBackOfficeHeader()
    {
        if (Tools::getValue('configure') === $this->name) {
            $this->context->controller->addCSS($this->_path . 'views/css/admin.css');
            $this->context->controller->addJS($this->_path . 'views/js/admin.js');
        }
    }

    public function hookActionValidateOrder($params)
    {
        if (
            !Configuration::get('PS_SYNCAMO_PIPELINE') ||
            !Configuration::get('PS_SYNCAMO_STATUS') ||
            !Configuration::get('PS_SYNCAMO_USER_RESPONSIBLE') ||
            !Configuration::get('PS_SYNCAMO_TAGS')
        ) {
            PrestaShopLogger::addLog('Module "' . $this->name . '": required configuration values are missing.', 2);
            return;
        }

        $api_client = self::getAmoCRMApiClient();

        if ($api_client === null) {
            return;
        }

        try {
            $order = $params['order'];
            $address = new Address($this->context->cart->id_address_delivery);

            $lead_pipeline_id = Configuration::get('PS_SYNCAMO_PIPELINE');
            $lead_status_id = Configuration::get('PS_SYNCAMO_STATUS');
            $lead_price = $order->total_paid;
            $lead_responsible_user_id = Configuration::get('PS_SYNCAMO_USER_RESPONSIBLE');

            $lead_name = $this->context->customer->firstname . ' ' . $this->context->customer->lastname;
            $lead_phone = ($address->phone) ? $address->phone : $address->phone_mobile;
            $lead_email = $this->context->customer->email;
            $lead_tags = explode(',', Configuration::get('PS_SYNCAMO_TAGS'));

            $order_products = $order->getProducts();
            $products = '';
            $i = 1;

            foreach ($order_products as $item) {
                $product_price_total = (int)$item['product_quantity'] * (float)$item['product_price'];
                $products .= $i . '. ' . htmlspecialchars($item['product_name']) . ' (x' . (int)$item['product_quantity'] . ') - ' . $product_price_total .  $this->context->currency->iso_code . PHP_EOL;
                $i++;
            }

            $lead_text = 'Order ID: ' . $order->id . PHP_EOL .
                'Products' . PHP_EOL .
                $products . PHP_EOL .

                'Payment details' . PHP_EOL .
                'Payment method: ' . $order->payment . PHP_EOL .
                'Total price: ' . $order->total_paid . $this->context->currency->iso_code . PHP_EOL . PHP_EOL .

                'Shipping details' . PHP_EOL .
                'First name: ' . $this->context->customer->firstname . PHP_EOL .
                'Last name: ' . $this->context->customer->lastname . PHP_EOL .
                'Phone: ' . $lead_phone . PHP_EOL .
                'Email: ' . $this->context->customer->email . PHP_EOL .
                'Country: ' . $address->country . PHP_EOL .
                'City: ' . $address->city . PHP_EOL .
                'Address 1: ' . $address->address1 . PHP_EOL .
                'Postcode: ' . $address->postcode . PHP_EOL . PHP_EOL .

                'Comments: ' . $order->getFirstMessage();

            $contact = new ContactModel();
            $contact->setName($lead_name);

            $customFieldsValues = new CustomFieldsValuesCollection();

            $phone = new MultitextCustomFieldValuesModel();
            $phone->setFieldCode('PHONE');
            $phone->setValues(
                (new MultitextCustomFieldValueCollection())
                    ->add(
                        (new MultitextCustomFieldValueModel())
                            ->setEnum('WORK')
                            ->setValue($lead_phone)
                    )
            );

            $email = new MultitextCustomFieldValuesModel();
            $email->setFieldCode('EMAIL');
            $email->setValues(
                (new MultitextCustomFieldValueCollection())
                    ->add(
                        (new MultitextCustomFieldValueModel())
                            ->setEnum('WORK')
                            ->setValue($lead_email)
                    )
            );

            $customFieldsValues->add($phone);
            $customFieldsValues->add($email);

            $contact->setCustomFieldsValues($customFieldsValues);

            $api_client->contacts()->addOne($contact);

            $lead = new LeadModel();
            $lead->setPipelineId($lead_pipeline_id);
            $lead->setStatusId($lead_status_id);
            $lead->setPrice($lead_price);
            $lead->setResponsibleUserId($lead_responsible_user_id);
            $lead->setName($lead_name);

            $tags = new TagsCollection();

            foreach ($lead_tags as $name) {
                $tag = new TagModel();
                $tag->setName($name);
                $tags->add($tag);
            }

            $lead->setTags($tags);

            $api_client->leads()->addOne($lead);

            $links = new LinksCollection();
            $links->add($contact);

            $api_client->leads()->link($lead, $links);

            $common_note = new CommonNote();
            $common_note->setEntityId($lead->getId())
                ->setText($lead_text)
                ->setCreatedBy($lead_responsible_user_id);

            $notes = new NotesCollection();
            $notes->add($common_note);

            $notes_service = $api_client->notes(EntityTypesInterface::LEADS);
            $notes_service->add($notes);
        } catch (AmoCRMApiException $e) {
            PrestaShopLogger::addLog($e . PHP_EOL . json_encode($_POST), 2);
        }
    }

    private static function getAmoCRMApiClient()
    {
        if (self::$apiClient === null) {
            if (!file_exists(self::$fileAuth)) {
                PrestaShopLogger::addLog('Module "' . $this->name . '": auth.env file is missing.', 2);
                return;
            }

            $dotenv = new Dotenv(false);
            $dotenv->load(self::$fileAuth);

            if (!isset($_ENV['CLIENT_BASE_DOMAIN'], $_ENV['CLIENT_ID'], $_ENV['CLIENT_SECRET'], $_ENV['CLIENT_REDIRECT_URI'])) {
                PrestaShopLogger::addLog('Module "' . $this->name . '": required environment variables are missing.', 2);
                return;
            }

            define('FILE_AUTH_TOKEN', self::$fileAuthToken);

            $api_client = new AmoCRMApiClient($_ENV['CLIENT_ID'], $_ENV['CLIENT_SECRET'], $_ENV['CLIENT_REDIRECT_URI']);
            $api_client->getOAuthClient()->setBaseDomain($_ENV['CLIENT_BASE_DOMAIN']);

            try {
                function getToken()
                {
                    if (!file_exists(FILE_AUTH_TOKEN)) {
                        throw new \Exception('Module "' . $this->name . '": auth_token.json file is missing.');
                    }

                    $access_token = json_decode(file_get_contents(FILE_AUTH_TOKEN), true);

                    return new AccessToken([
                        'access_token' => $access_token['accessToken'],
                        'refresh_token' => $access_token['refreshToken'],
                        'expires' => $access_token['expires'],
                        'baseDomain' => $access_token['baseDomain'],
                    ]);
                }

                function saveToken($accessToken)
                {
                    if (
                        isset($accessToken['accessToken'])
                        && isset($accessToken['refreshToken'])
                        && isset($accessToken['expires'])
                        && isset($accessToken['baseDomain'])
                    ) {
                        $data = [
                            'accessToken' => $accessToken['accessToken'],
                            'refreshToken' => $accessToken['refreshToken'],
                            'expires' => $accessToken['expires'],
                            'baseDomain' => $accessToken['baseDomain'],
                        ];

                        file_put_contents(FILE_AUTH_TOKEN, json_encode($data));
                    } else {
                        throw new \Exception('Module "' . $this->name . '": invalid access token ' . var_export($accessToken, true));
                    }
                }

                $access_token = getToken();
                $api_client->setAccessToken($access_token)
                    ->setAccountBaseDomain($access_token->getValues()['baseDomain'])
                    ->onAccessTokenRefresh(
                        function (AccessTokenInterface $accessToken, string $baseDomain) {
                            saveToken(
                                [
                                    'accessToken' => $accessToken->getToken(),
                                    'refreshToken' => $accessToken->getRefreshToken(),
                                    'expires' => $accessToken->getExpires(),
                                    'baseDomain' => $baseDomain,
                                ]
                            );
                        }
                    );

                self::$apiClient = $api_client;
            } catch (\Exception $e) {
                PrestaShopLogger::addLog($e->getMessage(), 2);
            }
        }

        return self::$apiClient;
    }

    private function amoGetPipelines()
    {
        $api_client = self::getAmoCRMApiClient();

        if ($api_client !== null) {
            $pipelines_service = $api_client->pipelines();
            $pipelines_collection = $pipelines_service->get();

            return $pipelines_collection;
        }
    }

    private function amoGetUsers()
    {
        $api_client = self::getAmoCRMApiClient();

        if ($api_client !== null) {
            $users_service = $api_client->users();
            $users_collection = $users_service->get();

            return $users_collection;
        }
    }
}
