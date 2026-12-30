# kitodo-publication

Kitodo.Publication is free software, an extension for [TYPO3](https://typo3.org/) and part of the [Kitodo Digital Library Suite](https://en.wikipedia.org/wiki/Kitodo).
It implements the user and administrator interfaces for a [document and publication server](https://en.wikipedia.org/wiki/Institutional_repository).

## Development

### Running Tests

Tests and static analysis run in a Docker container with PHP 7.4.33. You need `docker` with the `compose` plugin. You do not need PHP on the host.

```bash
docker compose run --rm php composer install
docker compose run --rm php composer test      # PHPUnit unit tests
docker compose run --rm php composer analyse   # PHPStan static analysis
docker compose run --rm php composer mess      # PHPMD mess detection
```

The image is defined in `Build/Dockerfile`. It contains PHP and Composer. It does not contain TYPO3, a web server or a database.

## More information

* https://www.kitodo.org/
* http://www.b-i-t-online.de/sponsored/Kitodo

## METS cache

The API and the landing pages can keep the METS of remote documents in a cache, so that many
visitors at once do not all reach Fedora. The cache is off by default. To switch it on, set a
backend with tag support in `LocalConfiguration.php`:

```php
'SYS' => ['caching' => ['cacheConfigurations' => ['dpf_mets' => [
    'frontend' => \TYPO3\CMS\Core\Cache\Frontend\VariableFrontend::class,
    'backend' => \TYPO3\CMS\Core\Cache\Backend\RedisBackend::class,
    'options' => [
        'hostname' => '127.0.0.1',
        'database' => 4, // only for this cache, clearing the cache empties the database
        'compression' => true,
        'connectionTimeout' => 1,
        'defaultLifetime' => 604800,
    ],
]]]],
```

- The scheduler task "Caching framework garbage collection" must run for this backend. It removes old tags.
- A change in the backoffice clears the document and the documents related to it.
- After a change directly in Fedora, for example by a migration, clear the whole cache.

The landing page needs the address of the METS service in the TypoScript constant
`plugin.tx_dpf.settings.api.metsDisseminationUri`.

## Funding

Funded by European Regional Development Fund (EFRE)

![EFRE LOGO](./EFRE_EU.jpg)
