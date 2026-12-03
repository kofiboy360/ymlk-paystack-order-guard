# YMLK Paystack Order Guard

Stops paid Paystack orders being auto-cancelled: before WooCommerce cancels an unpaid Paystack order, and every 10 minutes for recent pending orders, it checks with Paystack and marks paid orders as paid.

Developed by [YMLK Technologies](https://ymlktechnologies.com).

## Install

Download the latest zip from `dist/` and upload it in **WordPress → Plugins → Add New → Upload Plugin**.

## Automatic updates

Every site with this plugin reads `update.json` from this public repository and shows new versions on its Plugins page like any other update.

## Releasing a new version

1. Change the code in `ymlk-paystack-order-guard/` and raise the version number in the plugin header (and version constant).
2. Build `dist/ymlk-paystack-order-guard-<version>.zip` (the zip contains the `ymlk-paystack-order-guard/` folder).
3. Update `update.json` (`version`, `package`, `released`, `changelog`) and push to `main`.

Every site checks `update.json` about twice a day; "Check for updates" on the Plugins page checks immediately.
