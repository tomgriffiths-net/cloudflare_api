<?php
class cloudflare_api{
    public static function init():void{
        settings::set('api_credentials',base64_encode(json_encode([])),false);

        if(!extensions::ensure('curl')){
            mklog(2,'Unable to use extension: curl');
        }
    }

    public static function setApiKey(string $key):bool{
        return self::setCredentialValue('api_key',$key);
    }
    public static function setEmail(string $email):bool{
        return self::setCredentialValue('email',$email);
    }
    public static function setZoneId(string $zoneId):bool{
        return self::setCredentialValue('zone_id',$zoneId);
    }
    public static function createSrvRecord(string $name, string $service, string $protocol, int $port, string $target, int $priority=0, int $weight=0):string|false{
        $zoneId = self::getCredentialValue('zone_id');
        if(!is_string($zoneId)){return false;}
        $url = 'https://api.cloudflare.com/client/v4/zones/' . $zoneId . '/dns_records';
        unset($zoneId);

        $email = self::getCredentialValue('email');
        if(!is_string($email)){return false;}
        $apiKey = self::getCredentialValue('api_key');
        if(!is_string($apiKey)){return false;}
        $headers = [
            'X-Auth-Email: ' . $email,
            'X-Auth-Key: ' . $apiKey,
            'Content-Type: application/json'
        ];
        unset($email);
        unset($apiKey);

        $data = [
            'type' => 'SRV',
            'name' => "_" . $service . "._" . $protocol . "." . $name,
            'data' => [
                'priority' => $priority,
                'weight' => $weight,
                'port' => $port,
                'target' => $target,
            ]
        ];

        $data = json_encode($data);
        if(!is_string($data)){return false;}

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $data);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);

        $response = curl_exec($ch);

        curl_close($ch);
        
        $result = json_decode($response, true);
        if(isset($result['success'])){
            if($result['success'] === true){
                return $result['result']['id'];
            }
        }
        echo "Cloudflare API Error:\n" . json_encode($result['errors'],JSON_PRETTY_PRINT) . "\n";
        
        return false;
    }
    public static function deleteRecord(string $recordId):bool{
        if(empty($recordId)){
            return false;
        }

        $zoneId = self::getCredentialValue('zone_id');
        if(!is_string($zoneId)){return false;}
        $url = 'https://api.cloudflare.com/client/v4/zones/' . $zoneId . '/dns_records' . '/' . $recordId;
        unset($zoneId);

        $email = self::getCredentialValue('email');
        if(!is_string($email)){return false;}
        $apiKey = self::getCredentialValue('api_key');
        if(!is_string($apiKey)){return false;}
        $headers = [
            'X-Auth-Email: ' . $email,
            'X-Auth-Key: ' . $apiKey,
            'Content-Type: application/json'
        ];
        unset($email);
        unset($apiKey);

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, "DELETE");
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if($httpCode == 200 || $httpCode == 201){
            $result = json_decode($response, true);
            if(isset($result['success'])){
                if($result['success'] === true){
                    return true;
                }
            }
        }
        return false;
    }

    private static function setCredentialValue($name,$value):bool{
        $data = self::readCreds();
        if(!is_array($data)){return false;}
        $data[$name] = base64_encode($value);

        $data = json_encode($data);
        if(!is_string($data)){return false;}
        $data = base64_encode($data);

        return settings::set('api_credentials',$data,true);
    }
    private static function getCredentialValue(string $name):string|false{
        $data = self::readCreds();
        if(!isset($data[$name]) || !is_string($data[$name])){
            return false;
        }
        
        return base64_decode($data[$name]);
    }
    private static function readCreds():array|false{
        $creds = settings::read('api_credentials');
        if(!is_string($creds)){return false;}
        $creds = base64_decode($creds);
        if(!is_string($creds)){return false;}
        $creds = json_decode($creds,true);
        if(!is_array($creds)){return false;}
        return $creds;
    }
}