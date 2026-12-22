# cloudflare_api
A PHP-CLI package for managing the DNS records of a domain on Cloudflare. The mcservers proxy page in the website package uses it to add DNS records for new proxy addresses.

# Setting up
1. In the Cloudflare dashboard, go to My Profile > API Tokens and create a token with the **Edit zone DNS** template, limited to your domain (Zone - DNS - Edit).
2. Run `cloudflare_api token` and paste the token when asked. It is asked for rather than typed after the command, so it doesn't end up in the command history or the logs.
3. Run `cloudflare_api zone <zone id>`. The zone ID is on the domain's Overview page in the dashboard.
4. Run `cloudflare_api status` to check it works.

A Global API Key still works instead of a token (`cloudflare_api key` and `cloudflare_api email <email>`), but Cloudflare recommends tokens as they can be limited to one domain's DNS. If both are set, the token is used.
The credentials are stored base64 encoded in the PHP-CLI settings file, which hides them from a glance but isn't encryption, so keep that file private.

# Commands
- **token**: Asks for an API token.
- **key**: Asks for a Global API Key (also needs email).
- **email <email>**: Sets the account email for the Global API Key.
- **zone <zone id>**: Sets the zone (domain) to manage.
- **status**: Checks the settings work and shows the domain.
- **records [name]**: Lists the domain's DNS records, or those with a name.

# Functions
- **setApiToken(string $token):bool**, **setApiKey(string $key):bool**, **setEmail(string $email):bool**, **setZoneId(string $zoneId):bool**: Set the credentials. Setting one to "" clears it.
- **isConfigured():bool**: Whether a zone and credentials are set (without checking them).
- **status():array**: Checks the settings with Cloudflare. Returns ['configured', 'zone', 'auth' ("token" or "key"), 'error'].
- **zoneName(bool $refresh=false):string|false**: The domain name of the zone, remembered after the first time. **configuredZone():?string** is the same but null when not set up.
- **listRecords(array $filters=[]):array|false**: The zone's DNS records (Cloudflare's record objects), optionally filtered, such as ['type' => "CNAME"].
- **findRecords(string $name, ?string $type=null):array|false**: The records with a name. A name without the domain has it added.
- **createRecord(array $record):string|false**: Creates a record from Cloudflare's record object, such as ['type' => "A", 'name' => "a", 'content' => "1.2.3.4"]. Not proxied and automatic TTL unless given. Returns the record id.
- **createCnameRecord(string $name, string $target, bool $proxied=false, string $comment=""):string|false**: Creates a CNAME record.
- **createSrvRecord(string $name, string $service, string $protocol, int $port, string $target, int $priority=0, int $weight=0):string|false**: Creates the SRV record _service._protocol.name.
- **deleteRecord(string $recordId):bool**: Deletes a record.
- **hostnameStatus(string $hostname, string $target, string $srvService="minecraft"):array**: The records of a hostname and of the hostname it should point at, see addHostnameAlias.
- **addHostnameAlias(string $hostname, string $target, ?int $port=null, int $defaultPort=25565, string $srvService="minecraft"):array**: Makes a hostname an alias of another with a DNS only CNAME record, plus an SRV record if the port isn't the default. It does nothing to a hostname that already has records, and refuses a target that goes through Cloudflare's proxy, as that doesn't pass Minecraft connections. Returns ['success', 'error', 'created'].
- **lastError():string**: Why the last call that failed failed.

The website can use status, zone, hostnameStatus and addHostnameAlias through communicator2_server (as cloudflare_api.zone and so on), or the old communicator server.
