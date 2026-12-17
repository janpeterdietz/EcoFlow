<?php

declare(strict_types=1);

class EcoFlowKonfigurator extends IPSModule
{
    private const ECOFLOW_API_HOST = 'https://api-e.ecoflow.com';
    private const POWERSTREAM_MODULE_ID = '{34EFCF0A-61F9-AC7E-2967-8F2CF0146A41}';
    private const STREAM_AC_MODULE_ID = '{9AA9E0BB-1467-5F91-09A4-023EAEA817E9}';

    public function Create()
    {
        // Never delete this line!
        parent::Create();

        $this->RegisterPropertyString('accessKey', '');
        $this->RegisterPropertyString('secretKey', '');

        $this->RegisterAttributeString('Mqtt_Password', '');
        $this->RegisterAttributeString('Mqtt_UserName', '');
        $this->RegisterAttributeString('Mqtt_ClientID', '');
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

        $this->SetReceiveDataFilter('.*"Konfiguration".*');

        $accessKey = trim($this->ReadPropertyString('accessKey'));
        $secretKey = trim($this->ReadPropertyString('secretKey'));

        if ($accessKey === '' || $secretKey === '') {
            $this->SetStatus(200);
            return;
        }

        $this->SetStatus(104);

        $deviceResponse = $this->deviceList();
        if (!is_array($deviceResponse)) {
            $this->SetStatus(200);
            return;
        }

        $clientId = isset($deviceResponse['eagleEyeTraceId'])
            ? substr((string)$deviceResponse['eagleEyeTraceId'], 0, 21)
            : '';
        if ($clientId === '') {
            $clientId = substr((string)random_int(10000000, 999999999), 0, 21);
        }

        $this->WriteAttributeString('Mqtt_ClientID', $clientId);

        $certResponse = $this->getMQTTCertification();
        if (!is_array($certResponse) || ($certResponse['message'] ?? '') !== 'Success' || !isset($certResponse['data']) || !is_array($certResponse['data'])) {
            $this->SetStatus(200);
            $this->LogMessage('getMQTTCertification fehlgeschlagen: ' . json_encode($certResponse), KL_WARNING);
            return;
        }

        $this->WriteAttributeString('Mqtt_Password', (string)($certResponse['data']['certificatePassword'] ?? ''));
        $this->WriteAttributeString('Mqtt_UserName', (string)($certResponse['data']['certificateAccount'] ?? ''));

        $this->SetStatus(102);
    }

    public function GetConfigurationForm()
    {
        $accessKey = trim($this->ReadPropertyString('accessKey'));
        $secretKey = trim($this->ReadPropertyString('secretKey'));

        if ($accessKey === '' || $secretKey === '') {
            $this->SetStatus(104);
            return json_encode([
                'elements' => $this->getFormElements(),
                'actions'  => [],
            ]);
        }

        $deviceResponse = $this->deviceList();
        if (!is_array($deviceResponse) || !isset($deviceResponse['data']) || !is_array($deviceResponse['data'])) {
            $this->SetStatus(200);
            return json_encode([
                'elements' => $this->getFormElements(),
                'actions'  => [],
            ]);
        }

        $availableDevices = [];
        $existingModuleIds = [
            self::POWERSTREAM_MODULE_ID,
            self::STREAM_AC_MODULE_ID,
        ];

        foreach ($deviceResponse['data'] as $device) {
            if (!is_array($device)) {
                continue;
            }

            $deviceName = (string)($device['deviceName'] ?? 'Unbekanntes Gerät');
            $serialNumber = (string)($device['sn'] ?? '');
            $productName = (string)($device['productName'] ?? '');

            if ($productName === '') {
                if (strncmp($deviceName, 'STREAM AC', 9) === 0) {
                    $productName = 'StreamAC';
                } else {
                    $this->LogMessage('Produkt unbekannt: ' . $deviceName, KL_NOTIFY);
                }
            }

            $moduleType = '';
            if ($productName === 'PowerStream') {
                $moduleType = self::POWERSTREAM_MODULE_ID;
            } elseif ($productName === 'StreamAC') {
                $moduleType = self::STREAM_AC_MODULE_ID;
            } else {
                $this->LogMessage('Produkt unbekannt', KL_NOTIFY);
            }

            $entry = [
                'name'         => $deviceName,
                'productName'  => $productName,
                'Seriennummer' => $serialNumber,
                'InstanzID'    => '0',
                'create'       => [
                    'moduleID'      => $moduleType,
                    'configuration' => [
                        'accessKey'    => $accessKey,
                        'secretKey'    => $secretKey,
                        'Seriennummer' => $serialNumber,
                        'deviceName'   => $productName,
                    ],
                ],
            ];

            foreach ($existingModuleIds as $existingModuleId) {
                foreach (IPS_GetInstanceListByModuleID($existingModuleId) as $instanceID) {
                    if ($serialNumber !== '' && $serialNumber === IPS_GetProperty($instanceID, 'Seriennummer')) {
                        $entry['instanceID'] = $instanceID;
                        $entry['deviceName'] = IPS_GetProperty($instanceID, 'deviceName');
                        $entry['name'] = IPS_GetName($instanceID);
                        break 2;
                    }
                }
            }

            $availableDevices[] = $entry;
        }

        if (count($availableDevices) === 0) {
            $availableDevices[] = [
                'name' => 'no devices found',
            ];
        }

        return json_encode([
            'elements' => $this->getFormElements(),
            'actions'  => [
                [
                    'type'    => 'Configurator',
                    'caption' => 'EcoFlow Konfigurator',
                    'delete'  => true,
                    'columns' => [
                        [
                            'name'    => 'name',
                            'caption' => 'Name',
                            'width'   => 'auto',
                        ],
                        [
                            'name'    => 'productName',
                            'caption' => 'productName',
                            'width'   => '200px',
                        ],
                        [
                            'name'    => 'Seriennummer',
                            'caption' => 'Seriennummer',
                            'width'   => '300px',
                        ],
                    ],
                    'values' => $availableDevices,
                ],
            ],
        ]);
    }

    private function getFormElements(): array
    {
        return [
            [
                'type'    => 'ValidationTextBox',
                'name'    => 'accessKey',
                'caption' => 'Access Key',
            ],
            [
                'type'    => 'PasswordTextBox',
                'name'    => 'secretKey',
                'caption' => 'Secret Key',
            ],
        ];
    }

    public function deviceList()
    {
        $url = self::ECOFLOW_API_HOST . '/iot-open/sign/device/list';
        $accessKey = $this->ReadPropertyString('accessKey');
        $secretKey = $this->ReadPropertyString('secretKey');

        $response = $this->getHttpUriRequest('GET', $url, [], $accessKey, $secretKey);
        $this->SendDebug(__FUNCTION__, 'deviceList: ' . json_encode($response), 0);

        if (is_array($response) && (($response['code'] ?? null) === '0')) {
            return $response;
        }

        return false;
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
