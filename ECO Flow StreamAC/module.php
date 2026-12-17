<?php

declare(strict_types=1);

class ECOFlowStreamAC extends IPSModule
{
    private const PARENT_MODULE_ID = '{F7A0DD2E-7684-95C0-64C2-D2A9DC47577B}';
    private const MQTT_DATA_ID = '{043EA491-0325-4ADD-8FC2-A30C8EEB4D3F}';
    private const ECOFLOW_API_HOST = 'https://api-e.ecoflow.com';

    public function Create()
    {
        // Never delete this line!
        parent::Create();

        $this->RequireParent(self::PARENT_MODULE_ID);

        $this->RegisterPropertyString('accessKey', '');
        $this->RegisterPropertyString('secretKey', '');
        $this->RegisterPropertyString('deviceName', '');
        $this->RegisterPropertyString('Seriennummer', '');

        $this->RegisterAttributeString('Mqtt_Password', '');
        $this->RegisterAttributeString('Mqtt_UserName', '');
        $this->RegisterAttributeString('Mqtt_ClientID', '');

        if (!IPS_VariableProfileExists('EF.feedGridMode')) {
            IPS_CreateVariableProfile('EF.feedGridMode', VARIABLETYPE_INTEGER);
            IPS_SetVariableProfileText('EF.feedGridMode', '', '');
            IPS_SetVariableProfileValues('EF.feedGridMode', 0, 1, 0);
            IPS_SetVariableProfileAssociation('EF.feedGridMode', 1, 'Off', '', -1);
            IPS_SetVariableProfileAssociation('EF.feedGridMode', 2, 'On', '', -1);
        }

        if (!IPS_VariableProfileExists('EF.status')) {
            IPS_CreateVariableProfile('EF.status', VARIABLETYPE_BOOLEAN);
            IPS_SetVariableProfileText('EF.status', '', '');
            IPS_SetVariableProfileValues('EF.status', 0, 1, 0);
            IPS_SetVariableProfileAssociation('EF.status', false, 'Offline', '', -1);
            IPS_SetVariableProfileAssociation('EF.status', true, 'Online', '', -1);
        }

        $this->RegisterVariableFloat('gridConnectionPower', 'gridConnectionPower', '~Watt', 10);
        $this->RegisterVariableFloat('sysGridConnectionPower', 'sysGridConnectionPower', '~Watt', 11);
        $this->RegisterVariableFloat('acTotalActivePower', 'acTotalActivePower', '~Watt', 12);
        $this->RegisterVariableFloat('ongridInActivePower', 'ongridInActivePower', '~Watt', 13);
        $this->RegisterVariableFloat('powGetSysLoadFromBp', 'powGetSysLoadFromBp', '~Watt', 14);
        $this->RegisterVariableFloat('chgPowerLoopRef', 'chgPowerLoopRef', '~Watt', 15);
        $this->RegisterVariableFloat('chgFromGridPowerLimited', 'chgFromGridPowerLimited', '~Watt', 16);

        $this->RegisterVariableFloat('lanSysHomeNeedPwr', 'lanSysHomeNeedPwr', '~Watt', 20);
        $this->RegisterVariableFloat('lanSysTargetPwr', 'lanSysTargetPwr', '~Watt', 21);
        $this->RegisterVariableFloat('powGetSysLoad', 'powGetSysLoad', '~Watt', 40);

        $this->RegisterVariableFloat('bmsBattSoc', 'bmsBattSoc', '~Valve.F', 30);
        $this->RegisterVariableFloat('backupReverseSoc', 'backupReverseSoc', '~Valve.F', 32);
        $this->EnableAction('backupReverseSoc');

        $this->RegisterVariableFloat('cmsMaxChgSoc', 'cmsMaxChgSoc', '~Valve.F', 34);
        $this->RegisterVariableFloat('cmsMinDsgSoc', 'cmsMinDsgSoc', '~Valve.F', 34);

        if (!IPS_VariableProfileExists('EF.operateMode')) {
            IPS_CreateVariableProfile('EF.operateMode', VARIABLETYPE_INTEGER);
            IPS_SetVariableProfileText('EF.operateMode', '', '');
            IPS_SetVariableProfileValues('EF.operateMode', 0, 1, 0);
            IPS_SetVariableProfileAssociation('EF.operateMode', 1, 'operateTouModeOpen', '', -1);
            IPS_SetVariableProfileAssociation('EF.operateMode', 2, 'operateScheduledOpen', '', -1);
            IPS_SetVariableProfileAssociation('EF.operateMode', 3, 'operateSelfPoweredOpen', '', -1);
            IPS_SetVariableProfileAssociation('EF.operateMode', 4, 'operateIntelligentScheduleModeOpen', '', -1);
        }

        $this->RegisterVariableInteger('operateMode', 'operateMode', 'EF.operateMode', 80);
        $this->EnableAction('operateMode');

        $this->RegisterVariableBoolean('operateTouModeOpen', 'operateTouModeOpen', '', 81);
        $this->RegisterVariableBoolean('operateScheduledOpen', 'operateScheduledOpen', '', 82);
        $this->RegisterVariableBoolean('operateSelfPoweredOpen', 'operateSelfPoweredOpen', '', 83);
        $this->RegisterVariableBoolean('operateIntelligentScheduleModeOpen', 'operateIntelligentScheduleModeOpen', '', 84);

        $this->RegisterVariableFloat('setAcChargingPower', 'setAcChargingPower', '~Watt', 99);
        $this->EnableAction('setAcChargingPower');

        $this->RegisterVariableInteger('feedGridMode', 'feedGridMode', 'EF.feedGridMode', 30);
        $this->EnableAction('feedGridMode');

        $this->RegisterVariableBoolean('status', 'status', 'EF.status', 30);
        $this->RegisterVariableString('gridConnectionSta', 'gridConnectionSta', '', 30);

        $this->RegisterTimer('UpdateConnect', 0, 'EF_UpdateConnect(' . $this->InstanceID . ');');
    }

    public function Destroy()
    {
        // Never delete this line!
        parent::Destroy();
    }

    public function ApplyChanges()
    {
        // Never delete this line!
        parent::ApplyChanges();

        $accessKey = trim($this->ReadPropertyString('accessKey'));
        $secretKey = trim($this->ReadPropertyString('secretKey'));
        $sn = trim($this->ReadPropertyString('Seriennummer'));

        if ($accessKey === '' || $secretKey === '' || $sn === '') {
            $this->SetStatus(200);
            return;
        }

        $this->SetStatus(104);
        $this->SetReceiveDataFilter('.*' . preg_quote($sn, '/') . '.*');

        $response = $this->getMQTTCertification();
        if (!is_array($response)) {
            $this->SetStatus(200);
            $this->LogMessage('getMQTTCertification lieferte keine gültige Antwort', KL_WARNING);
            return;
        }

        $clientId = isset($response['eagleEyeTraceId']) ? substr((string)$response['eagleEyeTraceId'], 0, 21) : '';
        if ($clientId === '') {
            $clientId = substr((string)random_int(10000000, 999999999), 0, 21);
        }

        if (($response['message'] ?? '') !== 'Success' || !isset($response['data']) || !is_array($response['data'])) {
            $this->SetStatus(200);
            $this->LogMessage('getMQTTCertification fehlgeschlagen: ' . json_encode($response), KL_WARNING);
            return;
        }

        $password = (string)($response['data']['certificatePassword'] ?? '');
        $userName = (string)($response['data']['certificateAccount'] ?? '');
        $mqttUrl = (string)($response['data']['url'] ?? '');
        $mqttPort = (int)($response['data']['port'] ?? 0);

        $this->WriteAttributeString('Mqtt_Password', $password);
        $this->WriteAttributeString('Mqtt_UserName', $userName);
        $this->WriteAttributeString('Mqtt_ClientID', $clientId);

        $thisInstance = IPS_GetInstance($this->InstanceID);
        $splitterId = (int)($thisInstance['ConnectionID'] ?? 0);
        if ($splitterId <= 0 || !IPS_InstanceExists($splitterId)) {
            $this->SetStatus(200);
            return;
        }

        $splitterInstance = IPS_GetInstance($splitterId);
        IPS_SetName($splitterId, 'EcoFlow Mqtt Client(' . $this->InstanceID . ')');

        $subscriptions = [
            ['Topic' => '/open/' . $userName . '/' . $sn . '/quota', 'QoS' => 0],
            ['Topic' => '/open/' . $userName . '/' . $sn . '/status', 'QoS' => 0],
            ['Topic' => '/open/' . $userName . '/' . $sn . '/set_reply', 'QoS' => 0],
        ];

        $oldSubscriptions = [];
        $oldConfigRaw = IPS_GetConfiguration($splitterId);
        if (is_string($oldConfigRaw) && $oldConfigRaw !== '') {
            $oldConfig = json_decode($oldConfigRaw, true, 4);
            if (is_array($oldConfig) && isset($oldConfig['Subscriptions'])) {
                $decodedSubs = json_decode((string)$oldConfig['Subscriptions'], true, 4);
                if (is_array($decodedSubs)) {
                    $oldSubscriptions = $decodedSubs;
                }
            }
        }

        $mergedSubscriptions = array_merge($subscriptions, $oldSubscriptions);

        $splitterConfig = [
            'ClientID'      => $clientId,
            'Password'      => $password,
            'Subscriptions' => json_encode($mergedSubscriptions, JSON_UNESCAPED_SLASHES),
            'UserName'      => $userName,
        ];

        IPS_SetConfiguration($splitterId, json_encode($splitterConfig, JSON_UNESCAPED_SLASHES));
        IPS_Sleep(1000);

        if (!IPS_ApplyChanges($splitterId)) {
            $this->LogMessage('Fehler beim Anwenden der MQTT-Splitter-Konfiguration', KL_WARNING);
        }

        $clientSocketId = (int)($splitterInstance['ConnectionID'] ?? 0);
        if ($clientSocketId > 0 && IPS_InstanceExists($clientSocketId)) {
            IPS_SetName($clientSocketId, 'EcoFlow Mqtt Client Socket(' . $splitterId . ')');

            $socketConfig = [
                'Host'       => $mqttUrl,
                'Open'       => true,
                'Port'       => $mqttPort,
                'UseSSL'     => true,
                'VerifyHost' => true,
                'VerifyPeer' => false,
            ];

            IPS_SetConfiguration($clientSocketId, json_encode($socketConfig));
            IPS_Sleep(1000);

            if (!IPS_ApplyChanges($clientSocketId)) {
                $this->LogMessage('Fehler beim Anwenden der MQTT-Socket-Konfiguration', KL_WARNING);
            }
        }

        $this->SetStatus(102);
        IPS_Sleep(5000);

        foreach ($this->GetMessageList() as $senderID => $messages) {
            foreach ($messages as $message) {
                $this->UnregisterMessage($senderID, $message);
            }
        }

        $updatedSplitter = IPS_GetInstance($splitterId);
        $updatedSocketId = (int)($updatedSplitter['ConnectionID'] ?? 0);
        if ($updatedSocketId > 0 && IPS_InstanceExists($updatedSocketId)) {
            $this->RegisterMessage($updatedSocketId, IM_CHANGESTATUS);
        }
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data)
    {
        $this->SendDebug('Sender ' . $SenderID, 'Message ' . $Message, 0);

        if ($Message === IM_CHANGESTATUS && IPS_InstanceExists($SenderID)) {
            $mqttClientStatus = (int)IPS_GetInstance($SenderID)['InstanceStatus'];
            $this->LogMessage('Status MQTT Client ' . $mqttClientStatus, KL_NOTIFY);
            $this->SetTimerInterval('UpdateConnect', $mqttClientStatus >= 200 ? 60 * 1000 : 0);
        }
    }

    public function setbackupReverseSoc(int $value)
    {
        $clampedValue = max(3, min(95, $value));
        $sn = $this->ReadPropertyString('Seriennummer');

        $payload = [
            'id'      => time(),
            'version' => '1.0',
            'sn'      => $sn,
            'cmdId'   => 17,
            'cmdFunc' => 254,
            'dirDest' => 1,
            'dirSrc'  => 1,
            'dest'    => 2,
            'needAck' => true,
            'params'  => ['cfgBackupReverseSoc' => $clampedValue],
        ];

        $this->publishCommand($payload, true);
    }

    public function setAcChargingPower(int $value)
    {
        $clampedValue = max(100, min(2000, $value));
        $sn = $this->ReadPropertyString('Seriennummer');

        $payload = [
            'id'      => time(),
            'version' => '1.0',
            'sn'      => $sn,
            'cmdId'   => 134,
            'cmdFunc' => 32,
            'dirDest' => 1,
            'dirSrc'  => 1,
            'dest'    => 2,
            'needAck' => true,
            'params'  => ['chgFromGridPowerLimited' => $clampedValue],
        ];

        $this->publishCommand($payload, false);
    }

    public function setfeedGridMode(int $value)
    {
        $clampedValue = max(1, min(2, $value));
        $sn = $this->ReadPropertyString('Seriennummer');

        $payload = [
            'id'      => time(),
            'version' => '1.0',
            'sn'      => $sn,
            'cmdId'   => 17,
            'cmdFunc' => 254,
            'dirDest' => 1,
            'dirSrc'  => 1,
            'dest'    => 2,
            'needAck' => true,
            'params'  => ['cfgFeedGridMode' => $clampedValue],
        ];

        $this->publishCommand($payload, true);
    }

    public function setoperateMode(int $value)
    {
        $clampedValue = max(1, min(4, $value));
        $this->LogMessage('setoperateMode Value ' . $clampedValue, KL_NOTIFY);

        switch ($clampedValue) {
            case 1:
                $params = ['acChgCfg' => ['chgSpeed' => 500], 'slowChgWatts' => 400];
                break;
            case 2:
                return;
            case 3:
                $params = ['cfgEnergyStrategyOperateMode' => ['operateSelfPoweredOpen' => true]];
                break;
            case 4:
                $params = ['cfgEnergyStrategyOperateMode' => ['operateIntelligentScheduleModeOpen' => true]];
                break;
            default:
                return;
        }

        $payload = [
            'id'      => time(),
            'version' => '1.0',
            'cmdId'   => 17,
            'cmdFunc' => 254,
            'dirDest' => 1,
            'dirSrc'  => 1,
            'dest'    => 2,
            'needAck' => true,
            'params'  => $params,
        ];

        $this->publishCommand($payload, true);
    }

    private function publishCommand(array $payload, bool $retain): void
    {
        $userName = $this->ReadAttributeString('Mqtt_UserName');
        $sn = $this->ReadPropertyString('Seriennummer');
        $topic = '/open/' . $userName . '/' . $sn . '/set';

        $sendData = [
            'DataID'           => self::MQTT_DATA_ID,
            'PacketType'       => 3,
            'QualityOfService' => 0,
            'Retain'           => $retain,
            'Topic'            => $topic,
            'Payload'          => json_encode($payload),
        ];

        $this->Send(json_encode($sendData));
    }

    public function RequestAction($Ident, $Value)
    {
        switch ($Ident) {
            case 'backupReverseSoc':
                $this->setbackupReverseSoc((int)$Value);
                break;
            case 'feedGridMode':
                $this->setfeedGridMode((int)$Value);
                break;
            case 'operateMode':
                $this->setoperateMode((int)$Value);
                break;
            case 'setAcChargingPower':
                $this->setAcChargingPower((int)$Value);
                break;
            default:
                $this->SendDebug(__FUNCTION__, 'Invalid Action: ' . $Ident, 0);
                break;
        }
    }

    public function Send(string $PayLoad)
    {
        $this->LogMessage('SendData ' . $PayLoad, KL_NOTIFY);
        $this->SendDataToParent($PayLoad);
    }

    public function ReceiveData($JSONString)
    {
        $data = json_decode($JSONString, true);
        $this->SendDebug(__FUNCTION__, $JSONString, 0);

        if (!is_array($data) || !isset($data['Payload'])) {
            $this->LogMessage('ReceiveData Daten fehlerhaft', KL_WARNING);
            return;
        }

        $payload = json_decode((string)$data['Payload'], true);
        if (!is_array($payload)) {
            return;
        }

        if (isset($payload['data']) && is_array($payload['data'])) {
            $configData = $payload['data'];
            if (array_key_exists('cfgBackupReverseSoc', $configData)) {
                $this->SetValue('backupReverseSoc', $configData['cfgBackupReverseSoc']);
                $this->LogMessage('ReceiveData Daten backupReverseSoc', KL_NOTIFY);
            }
            if (array_key_exists('cfgFeedGridMode', $configData)) {
                $this->SetValue('feedGridMode', $configData['cfgFeedGridMode']);
                $this->LogMessage('ReceiveData Daten cfgFeedGridMode', KL_NOTIFY);
            }
        }

        $directFloatKeys = [
            'cmsMaxChgSoc',
            'cmsMinDsgSoc',
            'gridConnectionPower',
            'sysGridConnectionPower',
            'ongridInActivePower',
            'acTotalActivePower',
            'powGetSysLoadFromBp',
            'lanSysHomeNeedPwr',
            'lanSysTargetPwr',
            'powGetSysLoad',
            'chgPowerLoopRef',
            'bmsBattSoc',
            'backupReverseSoc',
        ];

        foreach ($directFloatKeys as $key) {
            if (array_key_exists($key, $payload)) {
                $this->SetValue($key, (float)$payload[$key]);
            }
        }

        if (array_key_exists('gridConnectionSta', $payload)) {
            $this->SetValue('gridConnectionSta', (string)$payload['gridConnectionSta']);
        }

        if (array_key_exists('feedGridMode', $payload)) {
            $this->SetValue('feedGridMode', (int)$payload['feedGridMode']);
        }

        if (isset($payload['energyStrategyOperateMode']) && is_array($payload['energyStrategyOperateMode'])) {
            $strategy = $payload['energyStrategyOperateMode'];

            $modeMap = [
                'operateTouModeOpen'                 => 1,
                'operateScheduledOpen'               => 2,
                'operateSelfPoweredOpen'             => 3,
                'operateIntelligentScheduleModeOpen' => 4,
            ];

            foreach ($modeMap as $flagKey => $modeId) {
                if (array_key_exists($flagKey, $strategy)) {
                    $flagValue = (bool)$strategy[$flagKey];
                    if ($flagValue) {
                        $this->SetValue('operateMode', $modeId);
                    }
                    $this->SetValue($flagKey, $flagValue);
                }
            }
        }

        if (isset($payload['params']) && is_array($payload['params'])) {
            if (array_key_exists('status', $payload['params'])) {
                $this->SetValue('status', (bool)$payload['params']['status']);
            }
        }
    }

    public function UpdateConnect()
    {
        $thisInstance = IPS_GetInstance($this->InstanceID);
        $splitterId = (int)($thisInstance['ConnectionID'] ?? 0);
        if ($splitterId <= 0 || !IPS_InstanceExists($splitterId)) {
            return;
        }

        $splitterInstance = IPS_GetInstance($splitterId);
        $clientSocketId = (int)($splitterInstance['ConnectionID'] ?? 0);
        if ($clientSocketId <= 0 || !IPS_InstanceExists($clientSocketId)) {
            return;
        }

        $mqttClientStatus = (int)IPS_GetInstance($clientSocketId)['InstanceStatus'];
        if ($mqttClientStatus >= 200) {
            $this->LogMessage('UpdateConnect Status Mqtt Client: ' . $mqttClientStatus, KL_NOTIFY);
        }
    }

    public function getMQTTCertification()
    {
        $url = self::ECOFLOW_API_HOST . '/iot-open/sign/certification';
        $accessKey = $this->ReadPropertyString('accessKey');
        $secretKey = $this->ReadPropertyString('secretKey');

        return $this->getHttpUriRequest('GET', $url, [], $accessKey, $secretKey);
    }

    private function getHttpUriRequest($httpMethod, $url, $req, $accessKey, $secretKey)
    {
        $nonce = $this->createNonce();
        $timestamp = $this->createTimestamp();
        $signature = $this->generateSignature($nonce, $timestamp, $req, $accessKey, $secretKey);

        $headers = [
            'Content-Type: application/json;charset=UTF-8',
            'accessKey:' . $accessKey,
            'nonce:' . $nonce,
            'timestamp:' . $timestamp,
            'sign:' . $signature,
        ];

        $curl = curl_init($url);
        if ($curl === false) {
            throw new RuntimeException('Failed to initialize cURL');
        }

        curl_setopt($curl, CURLOPT_URL, $url);
        curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($curl, CURLOPT_TIMEOUT, 10);
        curl_setopt($curl, CURLOPT_HTTPHEADER, $headers);

        if ($httpMethod === 'PUT' || $httpMethod === 'POST') {
            curl_setopt($curl, CURLOPT_CUSTOMREQUEST, $httpMethod);
            curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($req));
        } elseif ($httpMethod !== 'GET') {
            curl_close($curl);
            throw new Exception('HTTP method not supported');
        }

        $rawResponse = curl_exec($curl);
        curl_close($curl);

        if (!is_string($rawResponse) || $rawResponse === '') {
            return null;
        }

        $decoded = json_decode($rawResponse, true);
        return is_array($decoded) ? $decoded : null;
    }

    private function generateSignature(string $nonce, string $timestamp, array $data, $accessKey, $secretKey): string
    {
        $flattenedData = $this->flattenData($data);
        ksort($flattenedData, SORT_STRING);

        $signatureBase = http_build_query($flattenedData);
        $signatureBase = urldecode($signatureBase);
        $signatureBase .= sprintf('&accessKey=%s&nonce=%s&timestamp=%s', $accessKey, $nonce, $timestamp);
        $signatureBase = ltrim($signatureBase, '&');

        $signatureBytes = hash_hmac('sha256', $signatureBase, $secretKey, true);

        return bin2hex($signatureBytes);
    }

    private function flattenData(array $data, string $prefix = ''): array
    {
        $flattened = [];
        foreach ($data as $key => $value) {
            if (is_integer($key)) {
                $newKey = $prefix === '' ? (string)$key : sprintf('%s[%d]', $prefix, $key);
            } else {
                $newKey = $prefix === '' ? (string)$key : sprintf('%s.%s', $prefix, $key);
            }
            $newKey = rtrim($newKey, '.');

            if (is_array($value)) {
                $flattened = array_merge($flattened, $this->flattenData($value, $newKey));
                continue;
            }

            $flattened[$newKey] = $value;
        }

        return $flattened;
    }

    private function createNonce(): string
    {
        return (string)random_int(100000, 999999);
    }

    private function createTimestamp(): string
    {
        $dateTime = new DateTime('now', new DateTimeZone('UTC'));
        $formatted = (float)$dateTime->format('U.u');

        return (string)round($formatted * 1000);
    }
}
