# Store Setup Problems

Fixes for a marketplace that is installed but does not look or behave as expected.

## Services do not show up

1. Go to **Settings > Permalinks** and click **Save Changes**.
2. Check the service is published, not a draft or waiting for review.
3. Check the service has at least one category.
4. Clear your site cache and your browser cache.

If one service is missing from a grid while others show, check whether its vendor is on vacation. A vendor on vacation is left out of the catalog, search and every services grid until vacation ends; their direct links still work.

## Pages show a 404 error

Go to **Settings > Permalinks** and click **Save Changes**. Then check the page is published and chosen in **Sell Services > Settings > Pages**.

## People cannot sign up as vendors

1. Go to **Settings > General** and tick **Anyone can register**.
2. Go to **Sell Services > Settings > Vendor settings** and turn vendor registration on.
3. If vendors need your approval, approve them at **Sell Services > Vendors > Pending**.

## The update did not create a Log In page

That is intended: updating never changes how your site signs in. To use the marketplace's own sign-in page, go to **Settings > Pages > Log In** and click **Create Page**. See [Pages Setup](../platform-settings/pages-setup.md).

## Log in links go to a page I do not want

Go to **Settings > Pages > Log In** and choose **None (use this site's own login)**. The plugin then leaves every login link alone.

## Emails do not arrive

1. Reset a password to see whether any WordPress email arrives.
2. Install an SMTP plugin such as WP Mail SMTP or FluentSMTP.
3. Check the spam folder.
4. Check the email type is turned on in **Sell Services > Settings > Emails**.

## Buyer requests do not expire on time

Expiry runs on WordPress cron, which needs site visits to run. On a quiet site, set up a real server cron job that loads your site every 15 minutes. The free WP Crontrol plugin shows what is scheduled.

## Delivery files do not upload

1. Check the file is under the size limit in **Sell Services > Settings > System** (10 MB by default).
2. Check its file type is allowed.
3. Check your host's PHP upload limit, which can be lower than the plugin's.
4. Check the server has free disk space.

## The marketplace is slow

1. Use a page caching plugin (WP Super Cache, W3 Total Cache or LiteSpeed Cache).
2. Use an object cache (Redis or Memcached) if your host offers one.
3. On a large marketplace, a search plugin such as Relevanssi speeds up search.

## Related

- [Tax and Checkout Problems](02-tax-and-checkout.md)
- [Payments and Payouts Problems](03-payments-and-payouts.md)
- [FAQ](../faq/faq-troubleshooting.md)
