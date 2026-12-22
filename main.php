<?php
class cloudflare_api{
    private const API_URL = "https://api.cloudflare.com/client/v4";
    private static string $lastError = "";

    public static function init():void{
        settings::set('api_credentials', base64_encode(json_encode([])), false);

        if(!extensions::ensure('curl')){
            mklog(2, 'Unable to use extension: curl');
        }
    }
    public static function command($line):void{
        $lines = str_getcsv((string) $line, ' ', '"', "\\");
        $command = $lines[0] ?? "";

        // Secrets are asked for rather than typed after the command, so they don't end up in the command history or the logs.
        if($command === "token" || $command === "key"){
            echo ($command === "token" ? "Paste the API token" : "Paste the Global API Key") . " and press enter:\n";
            $value = readline(">");
            if(!is_string($value) || trim($value) === ""){
                echo "Nothing was entered, nothing changed\n";
                return;
            }
            $saved = $command === "token" ? self::setApiToken(trim($value)) : self::setApiKey(trim($value));
            echo ($saved ? "Saved" : "Failed to save") . "\n";
        }
        elseif($command === "email" && isset($lines[1])){
            echo (self::setEmail($lines[1]) ? "Saved" : "Failed to save") . "\n";
        }
        elseif($command === "zone" && isset($lines[1])){
            echo (self::setZoneId($lines[1]) ? "Saved" : "Failed to save") . "\n";
        }
        elseif($command === "status"){
            $status = self::status();
            if($status['configured']){
                echo "Connected to " . $status['zone'] . " using " . ($status['auth'] === "token" ? "an API token" : "a Global API Key") . "\n";
            }
            else{
                echo "Not working: " . $status['error'] . "\n";
            }
        }
        elseif($command === "records"){
            $records = isset($lines[1]) ? self::findRecords($lines[1]) : self::listRecords();
            if($records === false){
                echo "Failed: " . self::$lastError . "\n";
                return;
            }
            foreach($records as $record){
                echo str_pad($record['type'], 6) . " " . $record['name'] . " -> " . $record['content'] . (!empty($record['proxied']) ? " (proxied)" : "") . "\n";
            }
            echo count($records) . " record" . (count($records) === 1 ? "" : "s") . "\n";
        }
        else{
            echo "Commands: token, key, email <email>, zone <zone id>, status, records [name]\n";
        }
    }

    //Credentials
    /**
     * Sets the API token to use (recommended). It needs the Zone - DNS - Edit permission for the zone. Used instead of the Global API Key and email if both are set.
     */
    public static function setApiToken(string $token):bool{
        return self::setCredentialValue('api_token', trim($token));
    }
    /**
     * Sets the Global API Key to use, which also needs setEmail(). Cloudflare recommends an API token instead, see setApiToken().
     */
    public static function setApiKey(string $key):bool{
        return self::setCredentialValue('api_key', trim($key));
    }
    /**
     * Sets the email address of the Cloudflare account, used with the Global API Key.
     */
    public static function setEmail(string $email):bool{
        return self::setCredentialValue('email', trim($email));
    }
    /**
     * Sets the ID of the zone (domain) to manage, shown on the domain's Overview page in the Cloudflare dashboard.
     */
    public static function setZoneId(string $zoneId):bool{
        return self::setCredentialValue('zone_id', trim($zoneId));
    }
    /**
     * Whether a zone and a way to sign in are set (it doesn't check they work, status() does).
     */
    public static function isConfigured():bool{
        return self::getCredentialValue('zone_id') !== false && self::authHeaders() !== false;
    }
    /**
     * Why the last call that failed failed.
     */
    public static function lastError():string{
        return self::$lastError;
    }

    //Zone
    /**
     * The domain name of the zone, such as "example.com". Remembered after the first time it is fetched.
     *
     * @param bool $refresh Whether to fetch it from Cloudflare even if it is remembered.
     * @return string|false The domain name, or false if it couldn't be fetched (see lastError()).
     */
    public static function zoneName(bool $refresh=false):string|false{
        $zoneId = self::getCredentialValue('zone_id');
        if($zoneId === false){
            self::$lastError = "No zone ID is set";
            return false;
        }
        $remembered = self::getCredentialValue('zone_name');
        if(!$refresh && $remembered !== false && self::getCredentialValue('zone_name_for') === $zoneId){
            return $remembered;
        }

        $result = self::request("GET", "/zones/" . rawurlencode($zoneId));
        if($result === false){
            return false;
        }
        if(!is_string($result['result']['name'] ?? null)){
            self::$lastError = "Cloudflare didn't say the zone's name";
            return false;
        }
        $name = strtolower($result['result']['name']);
        self::setCredentialValue('zone_name', $name);
        self::setCredentialValue('zone_name_for', $zoneId);
        return $name;
    }
    /**
     * The zone's domain name if the credentials are set, without asking Cloudflare once it is remembered. Null if not set up or it can't be fetched.
     */
    public static function configuredZone():?string{
        if(!self::isConfigured()){
            return null;
        }
        $zone = self::zoneName();
        return $zone === false ? null : $zone;
    }
    /**
     * Checks the settings work.
     *
     * @return array ['configured' => bool, 'zone' => the domain name or null, 'auth' => "token", "key" or null, 'error' => why it isn't working].
     */
    public static function status():array{
        $auth = self::getCredentialValue('api_token') !== false ? "token" : (self::getCredentialValue('api_key') !== false ? "key" : null);
        if(!self::isConfigured()){
            $missing = self::getCredentialValue('zone_id') === false ? "a zone ID (cloudflare_api zone <id>)" : "an API token (cloudflare_api token)";
            return ['configured' => false, 'zone' => null, 'auth' => $auth, 'error' => "Not set up yet, it needs " . $missing];
        }
        $zone = self::zoneName(true);
        if($zone === false){
            return ['configured' => false, 'zone' => null, 'auth' => $auth, 'error' => self::$lastError];
        }
        return ['configured' => true, 'zone' => $zone, 'auth' => $auth, 'error' => ""];
    }

    //Records
    /**
     * Lists the zone's DNS records.
     *
     * @param array $filters Cloudflare's list filters, such as ['name' => "a.example.com", 'type' => "CNAME"].
     * @return array|false A list of Cloudflare's record objects (id, type, name, content, proxied, ttl, data for SRV...), or false on failure.
     */
    public static function listRecords(array $filters=[]):array|false{
        $zoneId = self::getCredentialValue('zone_id');
        if($zoneId === false){
            self::$lastError = "No zone ID is set";
            return false;
        }
        $records = [];
        for($page = 1; $page <= 50; $page++){
            $result = self::request("GET", "/zones/" . rawurlencode($zoneId) . "/dns_records", null, array_merge($filters, ['per_page' => 100, 'page' => $page]));
            if($result === false){
                return false;
            }
            foreach(is_array($result['result'] ?? null) ? $result['result'] : [] as $record){
                if(is_array($record)){
                    $records[] = $record;
                }
            }
            $totalPages = (int) ($result['result_info']['total_pages'] ?? 1);
            if($page >= $totalPages){
                break;
            }
        }
        return $records;
    }
    /**
     * The records with a name, such as "mc1.example.com" (a name without the domain has it added).
     *
     * @return array|false As listRecords().
     */
    public static function findRecords(string $name, ?string $type=null):array|false{
        $name = self::fullName($name);
        if($name === false){
            return false;
        }
        $filters = ['name' => $name];
        if($type !== null){
            $filters['type'] = strtoupper($type);
        }
        return self::listRecords($filters);
    }
    /**
     * Creates a DNS record from Cloudflare's record object, such as ['type' => "A", 'name' => "a.example.com", 'content' => "1.2.3.4"].
     * ttl defaults to automatic and proxied to false.
     *
     * @return string|false The new record's id, or false on failure (see lastError()).
     */
    public static function createRecord(array $record):string|false{
        $zoneId = self::getCredentialValue('zone_id');
        if($zoneId === false){
            self::$lastError = "No zone ID is set";
            return false;
        }
        if(!is_string($record['type'] ?? null) || !is_string($record['name'] ?? null)){
            self::$lastError = "A record needs a type and a name";
            return false;
        }
        $name = self::fullName($record['name']);
        if($name === false){
            return false;
        }
        $record['name'] = $name;
        $record['type'] = strtoupper($record['type']);
        $record += ['ttl' => 1];
        if(in_array($record['type'], ["A", "AAAA", "CNAME"], true)){
            $record += ['proxied' => false];
        }

        $result = self::request("POST", "/zones/" . rawurlencode($zoneId) . "/dns_records", $record);
        if($result === false){
            return false;
        }
        if(!is_string($result['result']['id'] ?? null)){
            self::$lastError = "Cloudflare didn't return the new record's id";
            return false;
        }
        mklog(1, "Created the " . $record['type'] . " record " . $record['name']);
        return $result['result']['id'];
    }
    /**
     * Creates a CNAME record, making a name an alias of another (DNS only, not proxied, unless asked).
     *
     * @return string|false The record id, or false on failure.
     */
    public static function createCnameRecord(string $name, string $target, bool $proxied=false, string $comment=""):string|false{
        $record = ['type' => "CNAME", 'name' => $name, 'content' => $target, 'proxied' => $proxied];
        if($comment !== ""){
            $record['comment'] = $comment;
        }
        return self::createRecord($record);
    }
    /**
     * Creates an SRV record "_service._protocol.name".
     *
     * @param string $name The name, such as "mc1" or "mc1.example.com".
     * @param string $service The service without the underscore, such as "minecraft".
     * @param string $protocol "tcp" or "udp".
     * @return string|false The record id, or false on failure.
     */
    public static function createSrvRecord(string $name, string $service, string $protocol, int $port, string $target, int $priority=0, int $weight=0):string|false{
        $name = self::fullName($name);
        if($name === false){
            return false;
        }
        return self::createRecord([
            'type' => "SRV",
            'name' => "_" . $service . "._" . $protocol . "." . $name,
            'data' => [
                'priority' => $priority,
                'weight' => $weight,
                'port' => $port,
                'target' => $target
            ]
        ]);
    }
    /**
     * Deletes a DNS record.
     */
    public static function deleteRecord(string $recordId):bool{
        $zoneId = self::getCredentialValue('zone_id');
        if($recordId === "" || $zoneId === false){
            self::$lastError = $recordId === "" ? "No record id was given" : "No zone ID is set";
            return false;
        }
        return self::request("DELETE", "/zones/" . rawurlencode($zoneId) . "/dns_records/" . rawurlencode($recordId)) !== false;
    }

    //Aliases
    /**
     * What DNS records a hostname and the hostname it should be an alias of have, for addHostnameAlias().
     *
     * @param string $hostname Such as "mc4.example.com".
     * @param string $target Such as "mc.example.com".
     * @param string $srvService The service of the SRV record that gives a port, such as "minecraft".
     * @return array ['success', 'error', 'inZone' (whether the hostname is in the zone), 'zone', 'records' (at the hostname), 'srv' (its SRV records),
     *               'aliasDone' (it is already a CNAME of the target), 'targetRecords', 'targetProxied' (the target goes through Cloudflare's proxy)].
     */
    public static function hostnameStatus(string $hostname, string $target, string $srvService="minecraft"):array{
        $status = ['success' => false, 'error' => "", 'inZone' => false, 'zone' => null, 'records' => [], 'srv' => [], 'aliasDone' => false, 'targetRecords' => [], 'targetProxied' => false];
        $hostname = strtolower(trim($hostname, ". \t"));
        $target = strtolower(trim($target, ". \t"));

        $zone = self::zoneName();
        if($zone === false){
            $status['error'] = self::$lastError;
            return $status;
        }
        $status['zone'] = $zone;
        if(!str_ends_with($hostname, "." . $zone)){
            $status['success'] = true;
            return $status;
        }
        $status['inZone'] = true;

        $records = self::findRecords($hostname);
        $srv = $records === false ? false : self::findRecords("_" . $srvService . "._tcp." . $hostname, "SRV");
        $targetRecords = $srv === false ? false : self::findRecords($target);
        if($records === false || $srv === false || $targetRecords === false){
            $status['error'] = self::$lastError;
            return $status;
        }

        $short = fn(array $record) => [
            'type' => (string) ($record['type'] ?? ""),
            'name' => (string) ($record['name'] ?? ""),
            'content' => (string) ($record['content'] ?? ""),
            'proxied' => !empty($record['proxied'])
        ];
        $status['records'] = array_map($short, $records);
        $status['srv'] = array_map($short, $srv);
        $status['targetRecords'] = array_map($short, $targetRecords);
        foreach($records as $record){
            if(($record['type'] ?? "") === "CNAME" && strtolower((string) ($record['content'] ?? "")) === $target){
                $status['aliasDone'] = true;
            }
        }
        foreach($targetRecords as $record){
            if(!empty($record['proxied'])){
                $status['targetProxied'] = true;
            }
        }
        $status['success'] = true;
        return $status;
    }
    /**
     * Makes a hostname an alias of another with a DNS only CNAME record, plus an SRV record if players need a port other than the default one.
     * For example mc4.example.com -> mc.example.com, so Minecraft players reach the same computer with a different address.
     *
     * @param string $hostname The new name, in the zone, such as "mc4.example.com".
     * @param string $target The existing name to point it at, such as "mc.example.com".
     * @param int|null $port The port players connect to, null to not make an SRV record.
     * @param int $defaultPort The port players use without an SRV record (25565 for Minecraft).
     * @param string $srvService The service of the SRV record, such as "minecraft".
     * @return array ['success' => bool, 'error' => string, 'created' => a list of what was made, such as "CNAME mc4.example.com -> mc.example.com"].
     */
    public static function addHostnameAlias(string $hostname, string $target, ?int $port=null, int $defaultPort=25565, string $srvService="minecraft"):array{
        $hostname = strtolower(trim($hostname, ". \t"));
        $target = strtolower(trim($target, ". \t"));
        $fail = fn(string $error, array $created=[]) => ['success' => false, 'error' => $error, 'created' => $created];

        if($hostname === $target){
            return $fail($hostname . " can't be an alias of itself");
        }
        $status = self::hostnameStatus($hostname, $target, $srvService);
        if(!$status['success']){
            return $fail($status['error']);
        }
        if(!$status['inZone']){
            return $fail($hostname . " isn't part of " . $status['zone']);
        }
        if($status['targetRecords'] === []){
            return $fail($target . " has no DNS records to point " . $hostname . " at");
        }
        if($status['targetProxied']){
            return $fail($target . " goes through Cloudflare's proxy (orange cloud), which doesn't pass Minecraft connections, so an alias of it wouldn't work. Set it to DNS only first");
        }

        $created = [];
        if(!$status['aliasDone']){
            if($status['records'] !== []){
                $existing = implode(", ", array_map(fn($record) => $record['type'] . " -> " . $record['content'], $status['records']));
                return $fail($hostname . " already has DNS records (" . $existing . "), so it was left as it is");
            }
            if(self::createCnameRecord($hostname, $target, false, "Added by PHP-CLI") === false){
                return $fail("Failed to make the CNAME record: " . self::$lastError);
            }
            $created[] = "CNAME " . $hostname . " -> " . $target;
        }

        if($port !== null && $port !== $defaultPort && $status['srv'] === []){
            if(self::createSrvRecord($hostname, $srvService, "tcp", $port, $target) === false){
                return $fail("Made the CNAME record but failed to make the SRV record for port " . $port . ": " . self::$lastError, $created);
            }
            $created[] = "SRV _" . $srvService . "._tcp." . $hostname . " -> " . $target . ":" . $port;
        }
        return ['success' => true, 'error' => "", 'created' => $created];
    }

    /**
     * @internal
     */
    /**
     * The calls cloudflare_api answers in communicator2_server, as cloudflare_api.<name>, for the website.
     * @internal
     */
    public static function communicator2Handlers():array{
        return [
            'status' => fn() => self::status(),
            'zone' => fn() => self::configuredZone(),
            'hostnameStatus' => fn(mixed $hostname, mixed $target, mixed $kind="minecraft") => self::hostnameStatus($hostname, $target, $kind),
            'addHostnameAlias' => fn(mixed $hostname, mixed $target, mixed $port=null, mixed $defaultPort=25565, mixed $kind="minecraft") => self::addHostnameAlias($hostname, $target, $port, $defaultPort, $kind),
        ];
    }
    /**
     * The same for the old communicator_server.
     * @internal
     */
    public static function communicatorServerActions():array{
        return [
            "status" => [
                "function" => "cloudflare_api::status"
            ],
            "zone" => [
                "function" => "cloudflare_api::configuredZone"
            ],
            "hostnameStatus" => [
                "function" => "cloudflare_api::hostnameStatus",
                "args" => ["--0", "--1", "--2"],
                "defArgs" => [2 => "minecraft"]
            ],
            "addHostnameAlias" => [
                "function" => "cloudflare_api::addHostnameAlias",
                "args" => ["--0", "--1", "--2", "--3", "--4"],
                "defArgs" => [2 => null, 3 => 25565, 4 => "minecraft"]
            ]
        ];
    }

    //Internal
    /**
     * A record name with the zone's domain on the end, unless it already has it.
     */
    private static function fullName(string $name):string|false{
        $name = strtolower(trim($name, ". \t"));
        $zone = self::zoneName();
        if($zone === false){
            return false;
        }
        if($name === "" || $name === "@"){
            return $zone;
        }
        return ($name === $zone || str_ends_with($name, "." . $zone)) ? $name : $name . "." . $zone;
    }
    private static function authHeaders():array|false{
        $token = self::getCredentialValue('api_token');
        if($token !== false){
            return ['Authorization: Bearer ' . $token];
        }
        $email = self::getCredentialValue('email');
        $key = self::getCredentialValue('api_key');
        if($email !== false && $key !== false){
            return ['X-Auth-Email: ' . $email, 'X-Auth-Key: ' . $key];
        }
        return false;
    }
    /**
     * Calls the Cloudflare API.
     *
     * @return array|false The decoded response if Cloudflare says it succeeded, otherwise false with lastError() set.
     */
    private static function request(string $method, string $path, ?array $body=null, array $query=[]):array|false{
        self::$lastError = "";
        $headers = self::authHeaders();
        if($headers === false){
            self::$lastError = "No API token (or Global API Key and email) is set";
            return false;
        }
        if(!function_exists('curl_init')){
            self::$lastError = "The curl extension isn't loaded";
            return false;
        }
        $headers[] = 'Accept: application/json';

        $url = self::API_URL . $path . ($query !== [] ? "?" . http_build_query($query) : "");
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        if($body !== null){
            $json = json_encode($body);
            if(!is_string($json)){
                self::$lastError = "Failed to encode the request";
                return false;
            }
            $headers[] = 'Content-Type: application/json';
            curl_setopt($ch, CURLOPT_POSTFIELDS, $json);
        }
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

        $response = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if($response === false){
            $error = curl_error($ch);
            self::$lastError = "Couldn't reach Cloudflare: " . $error
                . (stripos($error, "certificate") !== false ? " (PHP has no CA certificates for checking it, the PHP-CLI core's updateini sets them up)" : "");
            mklog(2, self::$lastError);
            return false;
        }

        $result = json_decode((string) $response, true);
        if(!is_array($result)){
            self::$lastError = "Cloudflare sent an unreadable response (HTTP " . $status . ")";
            mklog(2, self::$lastError);
            return false;
        }
        if(($result['success'] ?? false) !== true){
            $messages = [];
            foreach(is_array($result['errors'] ?? null) ? $result['errors'] : [] as $error){
                if(is_array($error)){
                    $messages[] = (string) ($error['message'] ?? "unknown error") . (isset($error['code']) ? " (" . $error['code'] . ")" : "");
                }
            }
            self::$lastError = "Cloudflare: " . ($messages !== [] ? implode("; ", $messages) : "HTTP " . $status);
            if($status === 401 || $status === 403){
                self::$lastError .= ". Check the API token has the Zone - DNS - Edit permission for this zone";
            }
            mklog(2, self::$lastError);
            return false;
        }
        return $result;
    }
    private static function setCredentialValue(string $name, string $value):bool{
        $data = self::readCreds();
        if(!is_array($data)){
            $data = [];
        }
        $data[$name] = base64_encode($value);

        $data = json_encode($data);
        if(!is_string($data)){
            return false;
        }
        return settings::set('api_credentials', base64_encode($data), true);
    }
    private static function getCredentialValue(string $name):string|false{
        $data = self::readCreds();
        if(!is_array($data) || !isset($data[$name]) || !is_string($data[$name])){
            return false;
        }
        $value = base64_decode($data[$name], true);
        return is_string($value) && $value !== "" ? $value : false;
    }
    private static function readCreds():array|false{
        $creds = settings::read('api_credentials');
        if(!is_string($creds)){
            return false;
        }
        $creds = base64_decode($creds, true);
        if(!is_string($creds)){
            return false;
        }
        $creds = json_decode($creds, true);
        return is_array($creds) ? $creds : false;
    }
}
