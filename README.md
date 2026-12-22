# wenprise/wpzhiku-license-client

Reusable WordPress license activation, one-time domain trial, and Plugin Update Checker (PUC) query-arg authentication client for WPZhiku License Manager.

## Features

- Compatible with PHP 7.4+ and versioned namespace (`Wenprise\LicenseClient\v1\`) for safe coexistence across multiple installed WordPress plugins.
- Integrates with `wpzhiku/v1/licenses/{activate,deactivate,trial}` endpoints.
- Supports one-click per-domain free trials with optional `customer_email` submission for expiry reminders.
- Automatically attaches `domain` and `license_key` to `yahnis-elsts/plugin-update-checker` requests.
- Includes a drop-in WordPress admin `SettingsRenderer` (license status badge, activation/trial/deactivation form, locked-state card, and inactive admin notice).

## Installation

```bash
composer require wenprise/wpzhiku-license-client
```

## Quick Start

```php
use Wenprise\LicenseClient\v1\Config;
use Wenprise\LicenseClient\v1\LicenseClient;
use Wenprise\LicenseClient\v1\SettingsRenderer;
use YahnisElsts\PluginUpdateChecker\v5\PucFactory;

$license_client = new LicenseClient(new Config([
    'product_slug'       => 'my-pro-plugin',
    'product_name'       => 'My Pro Plugin',
    'settings_page_slug' => 'my_pro_plugin_settings',
]));

// 1. Attach domain & license_key to PUC update checks
$update_checker = PucFactory::buildUpdateChecker(
    'https://api.wpcio.com/api/plugin/info/my-pro-plugin',
    MY_PRO_PLUGIN_FILE,
    'my-pro-plugin'
);
$license_client->attach_to_update_checker($update_checker);

// 2. Register license form handler & admin notice
$renderer = new SettingsRenderer($license_client);
$renderer->register_hooks();

// 3. Gate runtime features when inactive
if ($license_client->is_active()) {
    // Boot plugin features...
}
```

In your settings page's `license` tab:

```php
$renderer->render_notice();
$renderer->render_license_card();
```
