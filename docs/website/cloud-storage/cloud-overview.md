# Cloud Storage **[PRO]**

Cloud storage moves order files off your WordPress server onto a dedicated provider, so they stop filling your hosting disk and your web server stops sending them. Once a provider is active, every new delivery, requirement, message, dispute, contact, payment-receipt, buyer-request and digital-product file goes to your bucket.

---

## Why Use Cloud Storage?

By default, all delivery files (the work vendors upload for buyers) are stored on your WordPress server. This works fine for smaller marketplaces, but as your platform grows, file storage can become a bottleneck:

- **Disk space fills up** -- Large or frequent deliveries eat into your hosting storage
- **Downloads slow down** -- Your web server handles both page requests and file downloads
- **Bandwidth costs rise** -- Every file download counts against your hosting plan

Cloud storage solves all of these by moving files to a specialized service designed for exactly this purpose.

---

## What Changes With Cloud Storage

| Without Cloud | With Cloud Storage |
|--------------|-------------------|
| Files stored on your WordPress server | Files stored in a cloud bucket (S3, GCS, or DO Spaces) |
| Downloads served by your web server | Downloads served straight from your provider through a short-lived signed link |
| Limited by your hosting storage plan | Virtually unlimited storage |
| Bandwidth counts against hosting | Separate, affordable bandwidth |

The upload experience stays the same for vendors either way -- they upload through the familiar WordPress interface.

---

## Supported Providers

### Amazon S3

The industry standard for cloud storage, with proven reliability (99.999999999% durability) and regions worldwide. Pick a region near most of your buyers.

### Google Cloud Storage

Google's cloud storage, with multi-regional buckets for redundancy.

### DigitalOcean Spaces

S3-compatible storage with simple, predictable pricing: $5/month for 250GB storage and 1TB transfer. The easiest option for small to medium marketplaces.

---

## How File Delivery Works

With a provider active, the flow is:

1. A vendor uploads their delivery files through the order page (same as usual)
2. The plugin uploads each file to your cloud storage bucket and removes the local copy
3. If an upload fails, the local copy is kept and served instead, so a bucket outage never loses a delivery
4. When the buyer downloads, a permission-checked link on the order hands out a signed URL from the provider's own address, valid for 5 minutes. Files stay private in the bucket, so they are never served through a public CDN or custom domain.

Each stored file records which provider, bucket and region holds it, so files keep downloading from where they were uploaded after you switch provider or bucket. Files uploaded before version 2.0.0 record the provider only; see [Changing Bucket or Region](cloud-setup.md#changing-bucket-or-region). Files over a quarter of PHP's memory limit stay on your server (see [Fallback Behavior](cloud-setup.md#fallback-behavior)).

---

## Current File Storage (Without Cloud)

Until you enable cloud storage, files are stored locally:

- Order files go to a `wpss-order-files/` folder beside your WordPress folder when that is writable and not inside the web root (on a network, each site gets its own `site-N/` subfolder), otherwise to `wp-content/uploads/wpss-order-files/` with access rules added. Files already stored stay readable if that choice later changes
- Only the buyer, the vendor and site admins can download them
- Buyer request files and files sent with a message through a vendor's contact form use the same private store: request files open for people allowed to see that request's files, contact files for the two people in that conversation and site admins
- Storage is limited by your hosting plan

**Tips for managing local storage:**
- Set reasonable file size limits in **Settings > System**
- Monitor your disk usage through your hosting panel
- Consider upgrading your hosting storage if it fills up

---

## Related Guides

- [Setting Up Cloud Storage](cloud-setup.md) -- Step-by-step provider configuration
- [Advanced Settings](../platform-settings/advanced-settings.md) -- File upload limits and settings
