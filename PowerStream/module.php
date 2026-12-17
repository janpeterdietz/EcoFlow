<?php

declare(strict_types=1);

class PowerStream extends IPSModule
{
    private const PARENT_MODULE_ID = '{F7A0DD2E-7684-95C0-64C2-D2A9DC47577B}';
    private const MQTT_DATA_ID = '{043EA491-0325-4ADD-8FC2-A30C8EEB4D3F}';
    private const ECOFLOW_API_HOST = 'https://api-e.ecoflow.com';

    public function Create()
    {
        // Never delete this line!
        parent::Create();

        if (!IPS_VariableProfileExists('EF.Inverterstatus')) {
            IPS_CreateVariableProfile('EF.Inverterstatus', VARIABLETYPE_INTEGER);
            IPS_SetVariableProfileText('EF.Inverterstatus', '', '');
            IPS_SetVariableProfileValues('EF.Inverterstatus', 0, 6, 0);

            IPS_SetVariableProfileAssociation('EF.Inverterstatus', 0, 'unkown', '', -1);
            IPS_SetVariableProfileAssociation('EF.Inverterstatus', 1, 'idel', '', -1);
            IPS_SetVariableProfileAssociation('EF.Inverterstatus', 2, 'start', '', -1);
            IPS_SetVariableProfileAssociation('EF.Inverterstatus', 3, '?', '', -1);
            IPS_SetVariableProfileAssociation('EF.Inverterstatus', 4, '??', '', -1);
            IPS_SetVariableProfileAssociation('EF.Inverterstatus', 5, '???', '', -1);
            IPS_SetVariableProfileAssociation('EF.Inverterstatus', 6, 'Grid Connect', '', -1);
        }

        if (!IPS_VariableProfileExists('EF.Connectstatus')) {
            IPS_CreateVariableProfile('EF.Connectstatus', VARIABLETYPE_INTEGER);
            IPS_SetVariableProfileText('EF.Connectstatus', '', '');
            IPS_SetVariableProfileValues('EF.Connectstatus', 0, 2, 0);

            IPS_SetVariableProfileAssociation('EF.Connectstatus', 0, 'Offline', '', -1);
            IPS_SetVariableProfileAssociation('EF.Connectstatus', 1, 'Online', '', -1);
            IPS_SetVariableProfileAssociation('EF.Connectstatus', 2, 'Unkown', '', -1);
        }

        $this->RequireParent(self::PARENT_MODULE_ID);

        $this->RegisterPropertyString('accessKey', '');
        $this->RegisterPropertyString('secretKey', '');
        $this->RegisterPropertyString('deviceName', '');
        $this->RegisterPropertyString('Seriennummer', '');

        $this->RegisterAttributeString('Mqtt_Password', '');
        $this->RegisterAttributeString('Mqtt_UserName', '');
        $this->RegisterAttributeString('Mqtt_ClientID', '');

        $this->RegisterVariableFloat('pv1InputWatts', 'pv1InputWatts', '~Watt', 30);
        $this->RegisterVariableFloat('pv2InputWatts', 'pv2InputWatts', '~Watt', 30);
        $this->RegisterVariableFloat('OutputWatts', 'OutputWatts', '~Watt', 30);
        $this->RegisterVariableFloat('geneWatt', 'geneWatt', '~Watt', 30);
        $this->RegisterVariableFloat('permanentWatts', 'permanentWatts', '~Watt', 30);

        $this->EnableAction('permanentWatts');

        $this->RegisterVariableInteger('LastUpdateTime', 'Letztes Update', '~UnixTimestamp', 5);
        $this->RegisterVariableInteger('invStatue', 'inverter Status', 'EF.Inverterstatus', 6);
        $this->SetValue('invStatue', 0);

        $this->RegisterVariableInteger('Status', 'Status', 'EF.Connectstatus', 30);
        $this->SetValue('Status', 2);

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

        $clientId = isset($response['eagleEyeTraceId'])
            ? substr((string)$response['eagleEyeTraceId'], 0, 21)
            : '';
        if ($clientId === '') {
            $clientId = substr((string)random_int(10000000, 999999999), 0, 21);
        }

        if (($response['message'] ?? '') !== 'Success' || !isset($response['data']) || !is_array($response['data'])) {
            $this->SetStatus(200);
            $this->LogMessage('Start getMQTTCertification Daten falsch: ' . json_encode($response), KL_NOTIFY);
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

        $this->LogMessage(
            'Start MqttClient Splitter ' . $this->ReadPropertyString('deviceName') . print_r($mergedSubscriptions, true),
            KL_NOTIFY
        );

        $splitterConfig = [
            'ClientID'      => $clientId,
            'Password'      => $password,
            'Subscriptions' => json_encode($mergedSubscriptions, JSON_UNESCAPED_SLASHES),
            'UserName'      => $userName,
        ];

        IPS_SetConfiguration($splitterId, json_encode($splitterConfig, JSON_UNESCAPED_SLASHES));
        IPS_Sleep(1000);

        $result = IPS_ApplyChanges($splitterId);
        $this->LogMessage('Start MqttClient Splitter ' . $this->ReadPropertyString('deviceName'), KL_NOTIFY);
        if (!$result) {
            $this->LogMessage('Start MqttClient Splitter Fehler beim Anwenden', KL_NOTIFY);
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
                $this->LogMessage('Start MqttClient Socket Fehler beim Anwenden', KL_NOTIFY);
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

    public function test()
    {
        $userName = $this->ReadAttributeString('Mqtt_UserName');
        $sn = $this->ReadPropertyString('Seriennummer');
        $topic = '/open/' . $userName . '/' . $sn . '/quota';

        $payload = [
            'cmdId'   => 1,
            'cmdFunc' => 20,
            'param'   => ['permanentWatts' => ''],
        ];

        $sendData = [
            'DataID'           => self::MQTT_DATA_ID,
            'PacketType'       => 3,
            'QualityOfService' => 0,
            'Retain'           => true,
            'Topic'            => $topic,
            'Payload'          => json_encode($payload),
        ];

        $this->Send(json_encode($sendData));
    }

    public function setpermanentWatts(float $value)
    {
        $clampedWatts = max(600, min(800, (int)round($value)));
        $scaledValue = $clampedWatts * 10;

        $userName = $this->ReadAttributeString('Mqtt_UserName');
        $sn = $this->ReadPropertyString('Seriennummer');
        $topic = '/open/' . $userName . '/' . $sn . '/set';

        $payload = [
            'id'      => 1,
            'version' => '1.0',
            'cmdCode' => 'WN511_SET_PERMANENT_WATTS_PACK',
            'params'  => ['permanentWatts' => $scaledValue],
        ];

        $sendData = [
            'DataID'           => self::MQTT_DATA_ID,
            'PacketType'       => 3,
            'QualityOfService' => 0,
            'Retain'           => true,
            'Topic'            => $topic,
            'Payload'          => json_encode($payload),
        ];

        $this->Send(json_encode($sendData));
    }

    public function RequestAction($Ident, $Value)
    {
        switch ($Ident) {
            case 'permanentWatts':
                $this->setpermanentWatts((float)$Value);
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
            $this->LogMessage('ReceiveData Daten fehlerhaft', KL_NOTIFY);
            return;
        }

        $payload = json_decode((string)$data['Payload'], true);
        if (!is_array($payload)) {
            return;
        }

        if (isset($payload['params']) && is_array($payload['params'])) {
            $params = $payload['params'];

            if (array_key_exists('utcTime', $params)) {
                $this->SetValue('LastUpdateTime', (int)$params['utcTime']);
            }

            if (array_key_exists('invStatue', $params)) {
                $this->SetValue('invStatue', (int)$params['invStatue']);
            }

            if (array_key_exists('invOutputWatts', $params)) {
                $this->SetValue('OutputWatts', ((float)$params['invOutputWatts']) / 10);
            }

            if (array_key_exists('geneWatt', $params)) {
                $this->SetValue('geneWatt', ((float)$params['geneWatt']) / 10);
            }

            if (array_key_exists('permanentWatts', $params)) {
                $this->SetValue('permanentWatts', ((float)$params['permanentWatts']) / 10);
            }

            if (array_key_exists('pv1InputWatts', $params)) {
                $this->SetValue('pv1InputWatts', ((float)$params['pv1InputWatts']) / 10);
            }

            if (array_key_exists('pv2InputWatts', $params)) {
                $this->SetValue('pv2InputWatts', ((float)$params['pv2InputWatts']) / 10);
            }

            if (array_key_exists('status', $params)) {
                $this->SetValue('Status', (int)$params['status']);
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
