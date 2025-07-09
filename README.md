# cloudflare_api
This is a package for PHP-CLI that provides some cloudflare dns functions.

# Functions
- **setApiKey(string $key):bool**: Sets the API Key that will be used.

- **setEmail(string $email):bool**: Sets the Email that will be used.

- **setZoneId(string $zoneId):bool**: Sets the Zone ID that will be used.

- **createSrvRecord(string $name, string $service, string $protocol, int $port, string $target, int $priority=0, int $weight=0):string|false**: Creates an srv record using the set credentials. Returns the record id on success or false on failure.

- **deleteRecord(string $recordId):bool**: Deletes and srv record. Returns true on success or false on failure.