# SEO Features

WP Sell Services automatically adds structured data and SEO enhancements to your marketplace so your services can appear as rich results in Google. No setup or configuration required -- it works out of the box.

---

## What This Does for You

When someone searches Google for services like yours, structured data helps your listings stand out with extra information right in the search results:

- **Star ratings** displayed below your listing
- **Pricing information** visible before anyone clicks
- **Vendor name** and business details shown
- **Breadcrumb navigation** that helps Google understand your site structure

This means better visibility, higher click-through rates, and more qualified traffic to your marketplace.

---

## What Gets Added Automatically

### Service Listings

Every published service page gets structured data that tells Google:

- Service name and description
- Starting price and currency
- Average rating and number of reviews
- Vendor/provider information
- Service category
- Delivery timeframe
- Availability status

Google may use this information to display your services as rich results with star ratings and prices directly in search.

### Vendor Profiles

Vendor profile pages include structured data with:

- Vendor name and bio
- Profile photo
- Job title or tagline
- Average rating and review count

Each vendor profile is its own page in search: its canonical link, social-share URL and title are the vendor's own, with or without Yoast SEO, Rank Math or All in One SEO. Your theme and page builder treat a profile as your Vendors page, so the header and footer you set there apply.

The checkout of a single service (`/service-checkout/{id}/`) is your Service checkout page showing that service, so the browser tab, share preview, theme and SEO plugin all read that page. It is kept out of search (noindex), as a checkout is not a landing page. If you choose a different checkout or Vendors page, or set one of them as your front page, these addresses keep working without a Permalinks save.

### Category Pages

Category archive pages include structured data that lists the services within them, helping Google understand the relationship between your categories and service listings.

### Breadcrumbs

Service and category pages include breadcrumb data (e.g., Home > Services > Graphic Design > Logo Design) that can appear in Google search results as a navigational path.

### Your Marketplace

The homepage includes organization data with your site name, URL, description, and logo -- helping Google identify your marketplace as a business entity.

---

## Social Sharing

When someone shares a service page on Facebook, Twitter, or other platforms, the plugin automatically adds Open Graph and Twitter Card tags so the shared link shows:

- Service title and description
- Featured image
- Price information
- Your site name

This only applies if you are not already using a dedicated SEO plugin (like Yoast or Rank Math), which handles social tags on their own.

---

## Works With Your SEO Plugin

If you use Yoast SEO, Rank Math, or All in One SEO, WP Sell Services plays nicely with them:

- The plugin automatically detects your SEO plugin
- Meta descriptions and social tags are deferred to your SEO plugin
- With Yoast SEO or Rank Math, the service details are added to your SEO plugin's own structured data, so each service page carries them once, not twice
- With All in One SEO, or when your SEO plugin's structured data is switched off, WP Sell Services adds the service details itself
- Category, archive and vendor structured data always comes from WP Sell Services
- Service pages appear in your SEO plugin's sitemap

You do not need to configure anything special -- the integration is automatic.

---

## XML Sitemap

All published, active services are automatically included in the WordPress XML sitemap. This helps search engines discover and index your service listings. Paused or unpublished services are excluded, and so are the services of a vendor you have suspended, banned or rejected. Those service pages also ask search engines not to index them (noindex, follow) until the service or vendor is active again. The same rule applies through Yoast SEO and Rank Math. A vendor on vacation keeps their pages indexed and in the sitemap, so a short break costs no search ranking; buyers can read the page, but the order button stays off until the vendor is back.

---

## How to Verify It Is Working

You can confirm structured data is in place using free tools:

1. **Google Rich Results Test** -- Go to [search.google.com/test/rich-results](https://search.google.com/test/rich-results), paste a service page URL, and check for detected schemas
2. **Schema.org Validator** -- Go to [validator.schema.org](https://validator.schema.org/), paste a service URL, and review the detected data

Both tools will show you exactly what Google sees for each page.

---

## No Setup Needed

This is one of those features that just works. The plugin handles all the structured data, social sharing tags, and sitemap entries automatically. Focus on creating great services and building your marketplace -- the SEO foundations are already in place.
