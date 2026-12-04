# Store Tracking for GA4

A WordPress plugin that adds the Google tag (GA4), an optional Consent Mode v2 cookie banner and GA4 ecommerce events to a WooCommerce store. Events go straight to Google Analytics 4, so Google Tag Manager is not needed.

**Version:** 1.2.1

## Requirements

- WordPress 6.5 or later
- PHP 7.4 or later
- WooCommerce

The plugin declares compatibility with High-Performance Order Storage and the Cart and Checkout blocks.

## Installation

1. On this page, click **Code > Download ZIP**.
2. In WordPress, go to **Plugins > Add New > Upload Plugin** and upload the ZIP.
3. Activate **Store Tracking for GA4**.
4. Go to **Settings > Store Tracking** and enter your GA4 Measurement ID (`G-XXXXXXXXXX`).

Tracking stays off until an ID is saved.

## Tracked events

| Event | When it is sent |
| --- | --- |
| `view_item_list` | Products are listed on a page |
| `select_item` | A product in a list is clicked |
| `view_item` | A product page is viewed |
| `add_to_cart` | Products are added to the cart |
| `remove_from_cart` | Products are removed from the cart |
| `view_cart` | The cart page is viewed |
| `begin_checkout` | The checkout page is viewed |
| `add_shipping_info` | A shipping method is chosen, or the order is placed with the default one |
| `add_payment_info` | A payment method is chosen, or the order is placed with the default one |
| `purchase` | The order received page is viewed (once per order) |
| `apply_coupon` | A coupon is applied |
| `login` | A customer logs in (users who can edit posts or manage WooCommerce are skipped) |
| `sign_up` | A customer account is created |
| `contact_click` | A phone, email or WhatsApp link is clicked |
| `button_click` | A button or button-style link is clicked |

Cart changes are detected on the server, so classic, AJAX, block and custom order forms are all covered.

## Cookie consent

The built-in banner is **off by default**. While it is off, the plugin sets no consent defaults, so use another consent tool if your visitors need to give consent. To turn it on, add this to `wp-config.php`:

```php
define( 'STG_COOKIE_BANNER', true );
```

When on, it offers **Accept all**, **Analytics only** and **Reject**, and uses Google Consent Mode v2.

- In the EEA, the United Kingdom and Switzerland, consent is denied until the visitor chooses.
- Elsewhere, consent is granted by default.

To let visitors reopen the banner, add a link to `#cookie-settings`, or give an element the class `stg-cookie-settings`.

The privacy policy link in the banner uses the page set under **Settings > Privacy**.

## Configuration

Optional constants for `wp-config.php`:

| Constant | Default | Purpose |
| --- | --- | --- |
| `STG_GA4_ID` | not set | Overrides the ID saved in the admin |
| `STG_ITEM_ID` | `'id'` | Use `'id'` or `'sku'` as the item ID. Match your Merchant Center feed |
| `STG_COOKIE_BANNER` | `false` | Set to `true` to show the built-in consent banner |
| `STG_HIDE_PRICES_FROM_GUESTS` | `false` | Set to `true` to leave prices out of product, list and cart data for logged-out visitors |

Example:

```php
define( 'STG_ITEM_ID', 'sku' );
define( 'STG_COOKIE_BANNER', true );
```

## Custom button names

Add a `data-track` attribute to set the text reported by `button_click`:

```html
<a href="/quote" data-track="Request a quote">Get started</a>
```

## Uninstall

Deleting the plugin removes the saved GA4 ID and the "purchase already tracked" flag from orders.

## Changelog

- **1.2.1**: The cookie banner and consent defaults are now off by default.
- **1.2.0**: GA4 ID can be changed in the admin. No ID is built in.
- **1.1.0**: Sends events directly to GA4 without Tag Manager.
- **1.0.1**: Added uninstall cleanup and readme.
- **1.0.0**: First release.

## Author

**Abdullah Al Noman**

- Website: <https://nomanwc.com/>
- Support: [WhatsApp +880 1888 737916](https://wa.me/8801888737916)

## License

GPL-2.0-or-later
