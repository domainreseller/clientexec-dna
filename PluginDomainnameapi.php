<?php
use DomainNameApi\DomainNameAPI_PHPLibrary;

require_once 'modules/admin/models/RegistrarPlugin.php';
require_once 'plugins/registrars/domainnameapi/api.php';

class PluginDomainnameapi extends RegistrarPlugin
{
    public const MODULE_VERSION='4.0.15';
    public $features = [
        'nameSuggest' => false,
        'importDomains' => true,
        'importPrices' => true,
    ];


    /**
     * @var DomainNameAPI_PHPLibrary
     */
    private  $api;

    private $currencyRates = [];

    public function setup()
    {
        $this->api = new DomainNameAPI_PHPLibrary(
            $this->settings->get('plugin_Domainnameapi_Username'),
            $this->settings->get('plugin_Domainnameapi_Password'),
            (bool) $this->settings->get('plugin_Domainnameapi_Use testing server')
        );
        if (method_exists($this->api, 'setClientInfo')) { $this->api->setClientInfo('clientexec', self::MODULE_VERSION); }

    }

    public function getVariables()
    {
        $variables = [
            lang('Plugin Name') => [
                'type' => 'hidden',
                'description' => lang('How CE sees this plugin (not to be confused with the Signup Name)'),
                'value' => lang('Domain Name Api')
            ],
            lang('Use testing server') => [
                'type' => 'yesno',
                'description' => lang('Select Yes if you wish to use the testing environment, so that transactions are not actually made.'),
                'value' => 0
            ],
            lang('Username') => [
                'type' => 'text',
                'description' => lang('Enter your Reseller ID from the API Settings section of your Domain Name API panel.'),
                'value' => ''
            ],
            lang('Password')  => [
                'type' => 'password',
                'description' => lang('Enter your API Key from the API Settings section of your Domain Name API panel.'),
                'value' => '',
            ],
            lang('NameServer 1') => [
                'type' => 'text',
                'description' => lang('Enter Name Server #1, used in stand alone domains.'),
                'value' => '',
            ],
            lang('NameServer 2') => [
                'type' => 'text',
                'description' => lang('Enter Name Server #1, used in stand alone domains.'),
                'value' => '',
            ],
            lang('Supported Features') => [
                'type' => 'label',
                'description' => '* ' . lang('TLD Lookup') . '<br>* ' . lang('Domain Registration') . ' <br>* ' . lang('Domain Registration with ID Protect') . ' <br>* ' . lang('Existing Domain Importing') . ' <br>* ' . lang('Get / Set Nameserver Records') . ' <br>* ' . lang('Get / Set Contact Information') . ' <br>* ' . lang('Get / Set Registrar Lock') . ' <br>* ' . lang('Initiate Domain Transfer') . ' <br>* ' . lang('Automatically Renew Domain') . ' <br>* ' . lang('View EPP Code'),
                'value' => ''
            ],
            lang('Actions') => [
                'type' => 'hidden',
                'description' => lang('Current actions that are active for this plugin (when a domain isn\'t registered)'),
                'value' => 'Register'
            ],
            lang('Registered Actions') => [
                'type' => 'hidden',
                'description' => lang('Current actions that are active for this plugin (when a domain is registered)'),
                'value' => 'SetPrivacyWhois ('.lang('Toggle Privacy Whois').'),Renew (Renew Domain),DomainTransferWithPopup (Initiate Transfer)',
            ],
            lang('Registered Actions For Customer') => [
                'type' => 'hidden',
                'description' => lang('Current actions that are active for this plugin (when a domain is registered)'),
                'value' => 'SetPrivacyWhois ('.lang('Toggle Privacy Whois').')',
            ]
        ];

        return $variables;
    }

    public function checkDomain($params)
    {
        $this->setup();
        $domains = [];

        if (!empty($params['namesuggest'])) {
            $params['namesuggest'] = array_diff($params['namesuggest'], [$params['tld']]);
            array_unshift($params['namesuggest'], $params['tld']);
            $tldList = $params['namesuggest'];
        } else {
            $tldList = [$params['tld']];
        }

        $result = $this->api->CheckAvailability([$params['sld']], $tldList, '1', 'create');
        $this->logCall();

        // NameSuggest sends one entry per configured TLD, and a reseller that
        // imported the DNA price list has hundreds of them — well past the 20
        // domains the gateway accepts per bulk search, and slow enough on the
        // way there to hit the client's 30s timeout. Rather than fail the whole
        // lookup, drop the cross-sell suggestions and ask again for the single
        // TLD the customer actually typed: a narrower query is both inside the
        // cap and an order of magnitude faster. (BUG-10773)
        if ($this->isApiError($result) && count($tldList) > 1 && $this->narrowingMayHelp($result)) {
            $result = $this->api->CheckAvailability([$params['sld']], [$params['tld']], '1', 'create');
            $this->logCall();
        }

        // CheckAvailability() answers with either a list of rows or an error
        // envelope (['result' => 'ERROR', 'error' => [...]]). Both are arrays,
        // so the old is_array() test never reached its throw: it walked the
        // envelope instead and read offsets off the string 'ERROR'. On PHP 8
        // that is an uncaught TypeError — not an Exception — so ClientExec
        // cannot catch it, the lookup response dies mid-flight and the
        // customer is left on a spinner that never resolves. (BUG-10773)
        if ($this->isApiError($result)) {
            throw new CE_Exception($this->formatApiError($result));
        }

        foreach ($result as $results) {
            $status    = ($results['Status'] == 'notavailable') ? 1 : 0;
            $domains[] = [
                'tld'    => $results['TLD'],
                'domain' => $results['DomainName'],
                'status' => $status
            ];
        }

        return ['result' => $domains];
    }

    /**
     * A library call failed when it answers with an error envelope instead of
     * its normal payload, or with nothing usable at all.
     *
     * @param mixed $result
     * @return bool
     */
    private function isApiError($result)
    {
        return !is_array($result) || isset($result['result']);
    }

    /**
     * Would asking for fewer domains plausibly change the outcome?
     *
     * Size- and duration-driven failures (the bulk-search cap, timeouts,
     * gateway 5xx) clear up with a smaller query. A rejected key, an empty
     * balance or a throttled account do not — and retrying a throttled account
     * straight away only adds to the pressure that caused the 429.
     *
     * @param array $result
     * @return bool
     */
    private function narrowingMayHelp($result)
    {
        $code = (string) ($result['error']['Code'] ?? '');
        preg_match('/(\d+)/', $code, $m);

        return !in_array($m[1] ?? '', ['401', '402', '429'], true);
    }

    /**
     * The API's own wording for an error envelope. Message and Details are
     * frequently identical, so only add Details when it says something new.
     *
     * @param mixed $result
     * @return string
     */
    private function formatApiError($result)
    {
        $error   = (is_array($result) && isset($result['error'])) ? $result['error'] : [];
        $message = trim((string) ($error['Message'] ?? ''));
        $details = trim((string) ($error['Details'] ?? ''));

        if ($details !== '' && $details !== $message) {
            $message = trim($message . "\n" . $details);
        }

        return $message !== '' ? $message : lang('Domain availability check failed.');
    }

    /**
     * Initiate a domain transfer
     *
     * @param array $params
     */
    public function doDomainTransferWithPopup($params)
    {
        $userPackage = new UserPackage($params['userPackageId']);
        $transferid = $this->initiateTransfer($this->buildTransferParams($userPackage, $params));
        $userPackage->setCustomField("Registrar Order Id", $userPackage->getCustomField("Registrar") . '-' . $transferid);
        $userPackage->setCustomField('Transfer Status', $transferid);
        return $this->user->lang('Transfer has been initiated.');
    }

    /**
     * Register domain name
     *
     * @param array $params
     */
    public function doRegister($params)
    {
        $userPackage = new UserPackage($params['userPackageId']);
        $orderid = $this->registerDomain($this->buildRegisterParams($userPackage, $params));
        $userPackage->setCustomField("Registrar Order Id", $userPackage->getCustomField("Registrar") . '-' . $orderid);
        return $this->user->lang('{domain} has been registered.', ['domain' => $userPackage->getCustomField('Domain Name')]);
    }

    /**
     * Renew domain name
     *
     * @param array $params
     */
    public function doRenew($params)
    {
        $userPackage = new UserPackage($params['userPackageId']);
        $orderid = $this->renewDomain($this->buildRenewParams($userPackage, $params));
        $userPackage->setCustomField("Registrar Order Id", $userPackage->getCustomField("Registrar") . '-' . $orderid);
        return $this->user->lang('{domain} has been renewed.', ['domain' => $userPackage->getCustomField('Domain Name')]);
    }

    public function getTransferStatus($params)
    {
    }

    public function initiateTransfer($params)
    {
        $this->setup();
        // A transfer is always sold for one year; the library requires the period.
        $result = $this->api->Transfer($params['sld'] . '.' . $params['tld'], $params['eppCode'], 1, [], $this->trusteeRequired($params['tld']));
        $this->logCall($result);
        if ($result['result'] == 'OK') {
        } else {
            throw new CE_Exception($result['error']['Message'] . "\n" . $result['error']['Details']);
        }
    }

    public function renewDomain($params)
    {
        $this->setup();
        $result = $this->api->Renew($params['sld'] . '.' . $params['tld'], $params['NumYears']);
        $this->logCall($result);
        if ($result['result'] == 'OK') {
        } else {
            throw new CE_Exception($result['error']['Message'] . "\n" . $result['error']['Details']);
        }
    }

    public function registerDomain($params)
    {
        $this->setup();
        $nameServers = [];
        if (isset($params['NS1'])) {
            for ($i = 1; $i <= 12; $i++) {
                if (isset($params["NS$i"])) {
                    $nameServers[] = $params["NS$i"]['hostname'];
                } else {
                    break;
                }
            }
        }

        if (count($nameServers) == 0) {
            $nameServers = [
                $this->settings->get('plugin_Domainnameapi_NameServer 1'),
                $this->settings->get('plugin_Domainnameapi_NameServer 2')
            ];
        }

        $privacy = false;
        if (isset($params['package_addons']['IDPROTECT']) && $params['package_addons']['IDPROTECT'] == 1) {
            $privacy = true;
        }

        $result = $this->api->RegisterWithContactInfo($params['sld'] . '.' . $params['tld'], $params['NumYears'], [
                'Administrative' => $this->contactInfoToArray($params),
                'Billing'        => $this->contactInfoToArray($params),
                'Technical'      => $this->contactInfoToArray($params),
                'Registrant'     => $this->contactInfoToArray($params)
            ],
            $nameServers,
            true,
            $privacy,
            [],
            $this->trusteeRequired($params['tld'])
        );

        $this->logCall();

        if ($result['result'] == 'OK') {
        } else {
            throw new CE_Exception($result['error']['Message'] . "\n" . $result['error']['Details']);
        }
    }

    private function contactInfoToArray($params, $set = false)
{
    $contactInfo = [
        'FirstName'        => $params[$set ? 'Registrant_FirstName' : 'RegistrantFirstName'],
        'LastName'         => $params[$set ? 'Registrant_LastName' : 'RegistrantLastName'],
        'Company'          => $params[$set ? 'Registrant_OrganizationName' : 'RegistrantOrganizationName'],
        'EMail'            => $params[$set ? 'Registrant_EmailAddress' : 'RegistrantEmailAddress'],
        'AddressLine1'     => $params[$set ? 'Registrant_Address1' : 'RegistrantAddress1'],
        'AddressLine2'     => $params[$set ? 'Registrant_Address2' : 'RegistrantAddress2'],
        'City'             => $params[$set ? 'Registrant_City' : 'RegistrantCity'],
        'Country'          => $params[$set ? 'Registrant_Country' : 'RegistrantCountry'],
        'Fax'              => $params[$set ? 'Registrant_Fax' : 'RegistrantFax'],
        'Phone'            => $this->validatePhone($params[$set ? 'Registrant_Phone' : 'RegistrantPhone'], $params[$set ? 'Registrant_Country' : 'RegistrantCountry']),
        'PhoneCountryCode' => $this->validateCountryCode($params[$set ? 'Registrant_Phone' : 'RegistrantPhone'], $params[$set ? 'Registrant_Country' : 'RegistrantCountry']),
        'Type'             => 'Contact',
        'ZipCode'          => $params[$set ? 'Registrant_PostalCode' : 'RegistrantPostalCode'],
        'State'            => $params[$set ? 'Registrant_StateProvince' : 'RegistrantStateProvince'],
    ];

    if (!$set) {
        $contactInfo['Status'] = '';
    }

    return $contactInfo;
}

    private function validateCountryCode($country)
    {
        $query = "SELECT phone_code FROM country WHERE iso=? AND phone_code != ''";
        $result = $this->db->query($query, $country);
        if (!$row = $result->fetch()) {
            return '';
        }
        return $row['phone_code'];
    }

    private function validatePhone($phone, $country)
    {
        // strip all non numerical values
        $phone = preg_replace('/[^\d]/', '', $phone);

        if ($phone == '') {
            return $phone;
        }


        $code = $this->validateCountryCode($country);
        if ($code == '') {
            return $phone;
        }

        // check if code is already there
        $phone = preg_replace("/^($code)(\\d+)/", '+\1.\2', $phone);
        if ($phone[0] == '+') {
            return $phone;
        }

        // if not, prepend it
        return "+$code.$phone";
    }

    public function getContactInformation($params)
    {
        $this->setup();
        $result = $this->api->GetContacts($params['sld'] . '.' . $params['tld']);
        $this->logCall();
        if ($result['result'] == 'OK') {
            $info = [];
            foreach (['Administrative', 'Billing', 'Registrant', 'Technical'] as $type) {
                $data = $result['data']['contacts'][$type];
                $info[$type]['OrganizationName']    = [$this->user->lang('Organization'), $data['Company']];
                $info[$type]['FirstName']           = [$this->user->lang('First Name'), $data['FirstName']];
                $info[$type]['LastName']            = [$this->user->lang('Last Name'), $data['LastName']];
                $info[$type]['Address1']            = [$this->user->lang('Address') . ' 1', $data['Address']['Line1']];
                $info[$type]['Address2']            = [$this->user->lang('Address') . ' 2', $data['Address']['Line2']];
                $info[$type]['City']                = [$this->user->lang('City'), $data['Address']['City']];
                $info[$type]['StateProvince']       = [$this->user->lang('Province') . '/' . $this->user->lang('State'), $data['Address']['State']];
                $info[$type]['Country']             = [$this->user->lang('Country'), $data['Address']['Country']];
                $info[$type]['PostalCode']          = [$this->user->lang('Postal Code'), $data['Address']['ZipCode']];
                $info[$type]['EmailAddress']        = [$this->user->lang('E-mail'), $data['EMail']];
                $info[$type]['Phone']               = [$this->user->lang('Phone'), $data['Phone']['Phone']['Number']];
                $info[$type]['Fax']                 = [$this->user->lang('Fax'), $data['Phone']['Fax']['Number']];
            }
            return $info;
        } else {
            throw new CE_Exception($result['error']['Message'] . "\n" . $result['error']['Details']);
        }
    }

    public function setContactInformation($params)
    {
        $this->setup();
        $result = $this->api->SaveContacts(
            $params['sld'] . '.' . $params['tld'],
            [
                'Administrative' =>  $this->contactInfoToArray($params, true) ,
                'Billing' =>   $this->contactInfoToArray($params, true),
                'Technical' =>   $this->contactInfoToArray($params, true),
                'Registrant' =>   $this->contactInfoToArray($params, true),
            ]
        );
        $this->logCall();
        if ($result['result'] == 'OK') {
            return $this->user->lang('Contact Information updated successfully.');
        } else {
            throw new CE_Exception($result['error']['Message'] . "\n" . $result['error']['Details']);
        }
    }

    public function getNameServers($params)
    {
        $this->setup();
        $result = $this->api->SyncFromRegistry($params['sld'] . '.' . $params['tld']);
        $this->logCall();

        $info = [];

        if ($result["result"] == "OK") {

            $nameservers = isset($result["data"]["NameServers"][0]) ? $result["data"]["NameServers"] : [];

            return array_values($nameservers);
        } else {
            throw new CE_Exception($result['error']['Message'] . "\n" . $result['error']['Details']);
        }
    }

    public function setNameServers($params)
    {
        $this->setup();
        $nameservers = [];

        foreach ($params['ns'] as $value) {
            $nameservers[] = $value;
        }

        $result = $this->api->ModifyNameserver($params['sld'] . '.' . $params['tld'], $nameservers);
        $this->logCall();
        if ($result["result"] == "OK") {
        } else {
            throw new CE_Exception($result['error']['Message'] . "\n" . $result['error']['Details']);
        }
    }

    public function getGeneralInfo($params)
    {
        $this->setup();
        $domain = $params['sld'] . '.' . $params['tld'];
        if(isset($params['domain'])){
            $domain = $params['domain'];
        }
        $result = $this->api->SyncFromRegistry($domain);

        if ($result['result'] == 'OK') {
            $data = [];
            $data['domain'] = $result['data']['DomainName'];
            $data['expiration'] = $result['data']['Dates']['Expiration'];
            $data['is_registered'] = $result['data']['Status'] == 'ACTIVE';
            $data['is_expired'] = strtotime($result['data']['Dates']['Expiration'])>time();
            $data['registrationstatus'] = 'N/A';
            $data['purchasestatus'] = 'N/A';
            $data['is_locked'] = $result['data']['LockStatus']==='true';
            $data['is_privacy_protected'] = $result['data']['PrivacyProtectionStatus']==='true';

            return $data;
        } else {
            throw new Exception('Error fetching domain details.');
        }
    }

    public function fetchDomains($params)
    {
        $this->setup();
        $domainsList = [];

        $pageLength = 100000;
        $page=0;
        if ($params['next'] > $pageLength) {
            $page = ceil($params['next'] / $pageLength);
        }
        $getListArgs = [
            'PageSize'       => $pageLength,
            'PageNumber'     => $page,
            'OrderColumn'    => 'Id',
            'OrderDirection' => 'DESC',
        ];

        $result = $this->api->GetList($getListArgs);
        if (is_array($result['data']['Domains'])) {
            foreach ($result['data']['Domains'] as $domain) {

               $domainName = trim($domain['DomainName']);
                $temp = explode('.', $domainName);
                $sld = $temp[0];
                unset($temp[0]);
                $tld = implode('.', $temp);


                $data = [
                    'id' => $domain['ID'],
                    'sld' => $sld,
                    'tld' => $tld,
                    'exp' => $domain['Dates']['Expiration']
                ];
                $domainsList[] = $data;
            }
        }

        $metaData               = [];
        $metaData['total']      = (int)$result['TotalCount'];
        $metaData['next']       = $page * $pageLength + 1;
        $metaData['start']      = 1 + ($page - 1) * $pageLength;
        $metaData['end']        = min($page * $pageLength, $metaData['total']);
        $metaData['numPerPage'] = $pageLength;
        return [$domainsList, $metaData];
    }

    public function getRegistrarLock($params)
    {
        $this->setup();
        $result = $this->api->SyncFromRegistry($params['sld'] . '.' . $params['tld']);
        if ($result['result'] == 'OK') {
            return $result['data']['LockStatus'] == 'true';
        } else {
            throw new CE_Exception($result['error']['Message'] . "\n" . $result['error']['Details']);
        }
    }

    public function doSetRegistrarLock($params)
    {
        $userPackage = new UserPackage($params['userPackageId']);
        $this->setRegistrarLock($this->buildLockParams($userPackage, $params));
        return $this->user->lang('Updated Registrar Lock.');
    }

    public function setRegistrarLock($params)
    {
        $this->setup();
        $result = $this->api->SyncFromRegistry($params['sld'] . '.' . $params['tld']);
        if ($result['result'] == 'OK') {
            if ($result['data']['LockStatus'] == 'true') {
                $result = $this->api->DisableTheftProtectionLock($params['sld'] . '.' . $params['tld']);
            } else {
                $result = $this->api->EnableTheftProtectionLock($params['sld'] . '.' . $params['tld']);
            }
            $this->logCall();
            if ($result['result'] == 'OK') {
                $this->user->lang('Registrar Lock updated successfully.');
            } else {
                throw new CE_Exception($result['error']['Message'] . "\n" . $result['error']['Details']);
            }
        } else {
            throw new CE_Exception($result['error']['Message'] . "\n" . $result['error']['Details']);
        }
    }

    public function doSetPrivacyWhois($params): string
    {
        $userPackage = new UserPackage($params['userPackageId']);
        $domain      = $userPackage->getCustomField('Domain Name');


        if ($userPackage->status == PACKAGE_STATUS_PENDING) {
            return $this->user->lang("This domain is currently not active");
        }

        $params['domain']=$domain;
        $domainDetail = $this->getGeneralInfo($params);

        if (!is_array($domainDetail)) {
            return $this->user->lang("Error fetching domain details");
        }

        if ($domainDetail['is_privacy_protected']===true) {
            $modifyResult = $this->api->ModifyPrivacyProtectionStatus($domain, false);
        } else {
            $modifyResult = $this->api->ModifyPrivacyProtectionStatus($domain, true);
        }

        if($modifyResult['result'] != 'OK'){
            throw new CE_Exception($modifyResult['error']['Message'] . "\n" . $modifyResult['error']['Details']);
        }

        return $this->user->lang("Whois privacy for domain %s is now %s", $domain, $modifyResult['data']['PrivacyProtectionStatus'] ? "enabled" : "disabled");
    }

    public function getEPPCode($params)
    {
        $this->setup();
        $result = $this->api->SyncFromRegistry($params['sld'] . '.' . $params['tld']);
        if ($result['result'] == 'OK') {
            return $result['data']['AuthCode'];
        } else {
            throw new CE_Exception($result['error']['Message'] . "\n" . $result['error']['Details']);
        }
    }

    private function logCall()
    {
        CE_Lib::log(4, 'DomainName API Request:');
        CE_Lib::log(4, $this->api->getRequestData());

        CE_Lib::log(4, 'DomainName API Response:');
        CE_Lib::log(4, $this->api->getResponseData());
    }

    public function getDNS($params)
    {
        throw new CE_Exception('DNS Management is not currently supported.');
    }

    public function setDNS($params)
    {
        throw new CE_Exception('DNS Management is not currently supported.');
    }

    public function sendTransferKey($params)
    {
    }

    public function setAutorenew($params)
    {
    }

    public function checkNSStatus($params)
    {
    }

    public function registerNS($params)
    {
        $this->setup();
        $nameserver = $params['nsname'];
        $ip         = $params['nsip'];
        $result     = $this->api->AddChildNameServer($params['sld'] . '.' . $params['tld'], $nameserver, $ip);
        $this->logCall();
        if ($result['result'] == 'OK') {
            return $this->user->lang('Name Server registered successfully.');
        } else {
            throw new CE_Exception($result['error']['Message'] . "\n" . $result['error']['Details']);
        }
    }

    public function editNS($params)
    {
        $this->setup();
        $nameserver = $params['nsname'];
        $newIp      = $params['nsnewip'];
        $result     = $this->api->ModifyChildNameServer($params['sld'] . '.' . $params['tld'], $nameserver, $newIp);
        $this->logCall();
        if ($result['result'] == 'OK') {
            return $this->user->lang('Name Server updated successfully.');
        } else {
            throw new CE_Exception($result['error']['Message'] . "\n" . $result['error']['Details']);
        }
    }

    public function deleteNS($params)
    {
        $this->setup();
        $nameserver = $params['nsname'];
        $result     = $this->api->DeleteChildNameServer($params['sld'] . '.' . $params['tld'], $nameserver);
        $this->logCall();
        if ($result['result'] == 'OK') {
            return $this->user->lang('Name Server deleted successfully.');
        } else {
            throw new CE_Exception($result['error']['Message'] . "\n" . $result['error']['Details']);
        }
    }

    /**
     * The one-year price of an operation as the plain amount Clientexec expects. The API converts
     * the list to USD, but a price it has no exchange rate for comes back in its own currency,
     * e.g. TRY for the .tr family. Clientexec saves the amount in its default currency, so a price
     * in any other currency is converted with the rate from Settings > Billing > Currencies.
     *
     * Returns null when the price cannot be converted: importing the amount as it is would sell
     * the domain at a wrong price.
     */
    private function importPrice($row, $type)
    {
        $price = isset($row['pricing'][$type][1]) ? (float) $row['pricing'][$type][1] : 0.0;
        $code  = isset($row['currencies'][$type]) ? strtoupper(trim($row['currencies'][$type])) : '';

        if ($price <= 0 || $code === $this->defaultCurrency()) {
            return $price; // a price of 0 means the operation is not sold
        }

        $rate = $this->currencyRate($code);

        return $rate === null ? null : round($price / $rate, 2);
    }

    private function defaultCurrency()
    {
        $code = strtoupper(trim((string) $this->settings->get('Default Currency')));

        return $code === '' ? 'USD' : $code;
    }

    /**
     * How many units of the currency one unit of the default currency is worth, or null when
     * Clientexec has no usable rate for it.
     */
    private function currencyRate($code)
    {
        if ($code === '') {
            return null;
        }

        if (!array_key_exists($code, $this->currencyRates)) {
            $row  = $this->db->query('SELECT * FROM currency WHERE abrv = ?', $code)->fetch();
            $rate = isset($row['rate']) ? (float) $row['rate'] : 0.0;

            // Clientexec tells admins to enter 1 for a new currency until the real rate is known.
            $usable = $rate > 0 && $rate != 1 && (!isset($row['enabled']) || $row['enabled']);

            $this->currencyRates[$code] = $usable ? $rate : null;
        }

        return $this->currencyRates[$code];
    }

    /**
     * Whether the TLD can only be sold with the trustee service (currently .ru and .su). The API
     * refuses a registration or transfer on these TLDs without it, and refuses a transfer with it
     * on any other. When the TLD list cannot be read, false is returned and the API decides.
     */
    private function trusteeRequired($tld)
    {
        $tld      = strtolower(trim($tld, ' .'));
        $response = $this->api->GetTldList(1000);

        foreach (isset($response['data']) ? $response['data'] : [] as $row) {
            if (!empty($row['trusteerequired']) && strtolower(trim($row['tld'], ' .')) === $tld) {
                return true;
            }
        }

        return false;
    }

    /**
     * Adds the trustee fee to the registration, renewal and transfer prices of a TLD that can
     * only be sold with the trustee service (currently .ru and .su). The API charges the fee on
     * top of those prices, and Clientexec has no separate price for it. Any other TLD, including
     * those where the service is optional, comes back unchanged.
     *
     * Returns null when the fee is missing or in another currency than the price: importing the
     * price without it would sell the domain at a loss.
     */
    private function withTrusteeFee($row)
    {
        if (empty($row['trusteerequired'])) {
            return $row;
        }

        $fees = isset($row['pricing']['trustee']) ? $row['pricing']['trustee'] : [];
        if (!$fees) {
            return null;
        }

        foreach (['registration', 'renew', 'transfer'] as $type) {
            foreach (isset($row['pricing'][$type]) ? $row['pricing'][$type] : [] as $period => $price) {
                if ($price <= 0) {
                    continue; // a price of 0 means the operation is not sold
                }
                if ((isset($row['currencies'][$type]) ? $row['currencies'][$type] : '') !== (isset($row['currencies']['trustee']) ? $row['currencies']['trustee'] : '')) {
                    return null;
                }

                // For a term that is not listed the API multiplies the shortest term's fee.
                // The list is sorted by term, so that is the first one.
                $fee = isset($fees[$period]) ? $fees[$period] : reset($fees) * $period;

                $row['pricing'][$type][$period] = number_format($price + $fee, 4, '.', '');
            }
        }

        return $row;
    }

   public function getTLDsAndPrices($params)
{
    $this->setup();
    // REST gateway caps MaxResultCount at 1000 (returns 400 ModelState
    // for anything higher). Total catalogue is ~850 TLDs so 1000 covers
    // everything.
    $tldlist = $this->api->GetTldList(1000);
    $this->logCall();

    $tlds = [];
    if ($tldlist['result'] == 'OK') {
        foreach ($tldlist['data'] as $extension) {
            $extension = $this->withTrusteeFee($extension);
            if($extension !== null && strlen($extension['tld'])>1){
                $price_registration = $this->importPrice($extension, 'registration');
                $price_renew        = $this->importPrice($extension, 'renew');
                $price_transfer     = $this->importPrice($extension, 'transfer');

                if ($price_registration === null || $price_renew === null || $price_transfer === null) {
                    continue;
                }

                $tlds[$extension['tld']]['pricing']['register']=$price_registration;
                $tlds[$extension['tld']]['pricing']['renew']=$price_renew;
                $tlds[$extension['tld']]['pricing']['transfer']=$price_transfer;

            }
        }
        $missing = array_keys($this->currencyRates, null, true);
        if (!$tlds && $missing) {
            throw new CE_Exception(sprintf(
                'No prices were imported: they are in %1$s and your default currency is %2$s. Enable %1$s and enter the exchange rate in Settings > Billing > Currencies, then import again.',
                implode(', ', $missing),
                $this->defaultCurrency()
            ));
        }
        return $tlds;
    } else {
        throw new CE_Exception($tldlist['error']['Message'] . "\n" . $tldlist['error']['Details']);
    }


}

}
