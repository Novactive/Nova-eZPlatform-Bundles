# Novactive eZ SEO Bundle

# <i class="fa fa-cogs"></i> Install

## <i class="fa fa-spinner"></i> Installation steps

### Use Composer

Add the lib to your composer.json, run `composer require novactive/ezseobundle` to refresh dependencies.

Then inject the bundle in the `bundles.php` of your application.

```php
    Novactive\Bundle\eZSEOBundle\NovaeZSEOBundle::class => [ 'all'=> true ],
```

### Add routes

Make sure you add this route to your routing:

```yml
# config/routes.yaml

_novaezseo_routes:
    resource: '@NovaeZSEOBundle/Resources/config/routing/main.yaml'

```

### Override if needed admin config parameter by siteaccess

It is used in command Add field SEO in Content Type

```yml
novactive.novaseobundle.default.admin_user_id: NEW_ADMIN_ID
```

### Create the table

See the folder `bundle/Resources/sql`

You also need to run:

```bash
php bin/console ibexa:graphql:generate-schema
```

### Remove the Robots.txt (native RewriteRules )

Add a `#` at the beginning of the line

#### Nginx

```
#rewrite "^/robots\.txt" "/robots.txt" break;
```

#### Apache

```
#RewriteRule ^/robots\.txt - [L]
```

### Optional: Bulk metadata edit

Edit the SEO metas of many contents by uploading a spreadsheet. The feature is disabled unless both packages below
are installed.

1. Set up [Ibexa background tasks](https://doc.ibexa.co/en/4.6/infrastructure_and_maintenance/background_tasks/)
   (`ibexa/messenger`: package, tables, transport and worker).

   Do **not** set `EZPUBLISH_SITEACCESS` for the worker: URLs are resolved from their host.

2. Require PhpSpreadsheet:

```bash
composer require "phpoffice/phpspreadsheet:^1.29"
```

3. Create the tables `novaseo_bulk_request` and `novaseo_bulk_row`. Apply only their `CREATE TABLE` statements from:

```bash
php bin/console doctrine:schema:update --dump-sql
```

See [USAGE.md](USAGE.md#bulk-metadata-edit) to use the feature.
