=== Lantern Stoat ===
Contributors: purposebuiltautomation
Tags: wpforms, quote requests, follow up, sales, forms
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.2.4
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/old-licenses/gpl-2.0.html

Match WPForms quote requests to their emails. The paid team inbox shows overdue requests and records when someone picks them up.

== Description ==

Your customer asks for a quote. WPForms sends the usual notification. Lantern Stoat adds a reference to that notification so your team can locate the inquiry in its inbox. The paid service tracks which requests are still waiting, highlights overdue pickup and records when a site administrator takes responsibility. Pickup means a person agreed to handle the inquiry. Your business still contacts the customer.

The plugin connects a single WordPress site and one selected WPForms form to the Purpose Built Automation hosted service. The local receipt list can help diagnose form and mail setup. The hosted pickup inbox requires a current subscription. The paid plan is US$99 per site per year, with no setup fee. Select the form and authorize receipt synchronization first. Then open Stripe Checkout and return to Settings > Lantern Stoat to check the subscription. Use the Stripe billing portal to cancel renewal at the end of the paid period.

== Installation ==

1. Install and activate WPForms Lite and publish your quote form. Configure its usual notification to an address the business monitors.
2. Install Lantern Stoat on a single-site WordPress installation and activate it. Open Settings > Lantern Stoat.
3. Choose the form ID from WPForms > All Forms, authorize sharing its operational receipts and save changes.
4. Choose Continue to Stripe Checkout. Confirm the displayed recurring price, complete checkout, then return to Settings > Lantern Stoat and choose Check subscription. You can also reach this screen using the Settings link under Lantern Stoat on the Plugins page.
5. Send a test quote through the public form. Check its reference in the WPForms notification and pickup inbox. Use the pickup action when someone takes responsibility.
6. Open Billing in Lantern Stoat to manage your subscription.

== External services ==

Lantern Stoat uses Purpose Built Automation (PBA) for subscription verification and the hosted pickup inbox. Beginning checkout sends the site URL and a randomly generated private installation credential from WordPress to PBA. WordPress stores the credential, checkout session reference and original linked site address for reconnection and billing recovery. After an address change, a site administrator can still open the billing portal for the original subscription. Inbox access remains bound to the original site address. PBA uses its own Stripe account to bill the customer. Customers enter payment details on Stripe's hosted checkout. The plugin never receives card data or the seller's Stripe API key.

After you authorize form synchronization, PBA receives the form ID, quote reference and locally observed notification status. An administrator's pickup sends a site-specific opaque actor identifier to record the action. Status, inbox and billing requests use the saved installation binding. The plugin does not transmit visitor names, contact addresses, quote text or attachments to PBA. WPForms' ordinary notifications to your business follow the settings of that separate plugin.

AI/MCP pairing is optional. When an administrator clicks Generate 10-minute AI pairing code under Settings > Lantern Stoat > AI / MCP, WordPress sends site_url, site_key, session_id and site_admin to https://checkout.purposebuiltautomation.com/v1/leadflow/sites/mcp-pair. The site_admin field is an opaque, site-keyed HMAC-SHA256 of the WordPress administrator's user ID. The plugin never sends the raw user ID or saves the pairing code in WordPress.

Use the one-time code to authorize ChatGPT, Claude or Gemini via OAuth 2.0. The approved MCP server URLs are https://mcp.purposebuiltautomation.com/mcp and https://checkout.purposebuiltautomation.com/mcp. The connected client can read inbox status and record pickup.

Revoke the connector in each AI client to disconnect it immediately. To stop auto-renewal, open Settings > Lantern Stoat > Billing, choose Manage billing or cancel and cancel renewal in the Stripe billing portal. Paid access continues until the end of the paid period. Choose Unlink permanently in the plugin to stop sharing and new pairing from WordPress. Unlinking does not revoke existing client authorizations or stop billing.

* Service: https://purposebuiltautomation.com/lantern-stoat/
* Support and Knowledge Base: https://purposebuiltautomation.com/support/
* Service terms: https://purposebuiltautomation.com/terms/
* PBA privacy policy: https://purposebuiltautomation.com/privacy/
* Stripe terms: https://stripe.com/legal
* Stripe privacy policy: https://stripe.com/privacy

== Frequently Asked Questions ==

= What works before I subscribe? =

Save a form ID and leave receipt sharing unchecked. Lantern Stoat adds a reference to each WPForms notification and records the reference and mail status under Receipts on this site. You can keep using those features without an account. The hosted service tracks deadlines and records team pickup for new requests after you authorize sharing and connect your subscription.

= When does the lantern light up? =

Open or refresh the inbox. The lantern glows when the page shows an overdue request. Check the Overdue filter for those requests and copy a reference to find the original email. Visit other inbox pages to check older requests.

= Can I see whether the customer was contacted? =

The inbox records when an administrator takes responsibility. Your team still needs to reply to the customer and confirm that follow-up separately.

= What happens if the service is unavailable? =

Check Requests awaiting inbox sync. It keeps the oldest 250 unsynced references separately from the latest 100 diagnostic receipts. Restore connectivity, select the original form and enable sharing to retry an entry using its original reference. The pickup deadline starts at the first successful inbox sync. The local receipt shows the original submission time in UTC. If the queue fills, a persistent warning appears and newer unsynced entries move into the rotating diagnostic history. You can retry them from that history until they are displaced. Use the WPForms notifications to investigate an entry that has already rotated out. An email accepted by WordPress can still fail later at a mail provider.

= What happens when I upgrade? =

On activation or automatic update, Lantern Stoat copies earlier receipts, form settings, sharing choice, overflow time and subscription details. Current settings and receipts with the same reference take priority. The original leadflow_guard_ data stays on this site as a recovery copy. If verification fails or a partial subscription conflicts with the old connection, capture and sharing pause. Check WPForms notifications for missed requests. Restore matching connection details from a backup if needed. The next page load retries the upgrade.

= What happens when I uninstall? =

Deactivation pauses collection. Deletion removes current receipts, form settings and diagnostic warnings. A linked installation keeps its private subscription details for reconnection at the same address. After a completed migration, a linked reinstall starts with empty receipts and sharing off. WordPress keeps a small marker to prevent an older backup from restoring deleted data.

To remove the subscription link, choose Unlink permanently before deletion. This also forgets the matching legacy connection. Uninstall removes the old table and options only after a verified migration and only when neither version has a linked checkout. An unfinished migration or a separate legacy subscription leaves the old data intact. Uninstalling or unlinking does not cancel a subscription.

= How do I test with a local service? =

On a local or development installation with a loopback site address, set LANTERN_STOAT_LOCAL_API_BASE to an HTTP or HTTPS origin. The legacy LEADFLOW_GUARD_LOCAL_API_BASE works when the new setting is absent or empty. Both accept localhost, 127.0.0.1, [::1] or host.containers.internal with an optional port. Any invalid non-empty override blocks service requests, even when the other override is valid. With an override, the MCP URL must match that exact origin plus /mcp. HTTP pairing requires loopback. With both overrides absent or empty, the plugin uses the production service.

= Where can I get help? =

Visit https://purposebuiltautomation.com/support/ or contact Purpose Built Automation at https://purposebuiltautomation.com/contact/ with the plugin version and the issue you observed. Keep visitor details and credentials out of support messages.

== Changelog ==

= 0.2.4 =
* Add 1-click Gmail search and Outlook lookup links next to each opaque quote reference in Inbox and Receipts (zero visitor PII leaves WordPress).
* Recover receipts, settings and subscription links on activation and silent upgrades, including sites that ran 0.2.3. Report local storage failures.
* Honor the legacy local API override and block requests when either override is invalid.
* Validate MCP server URLs before showing pairing codes. Disclose pairing data, destinations and revocation steps.
* Clarify inbox refresh and paid access after stopping renewal.

= 0.2.3 =
* Add optional AI / MCP OAuth 2.0 pairing tab for paid installations (ChatGPT, Claude, and Gemini) and standardize all internal WordPress prefixes to lantern_stoat_*.

= 0.2.2 =
* Introduce the Lantern Stoat illustration and highlight overdue requests while keeping existing receipts and subscription links.

= 0.2.1 =
* Link to the self-service WordPress offer and its installation guide.

= 0.2.0 =
* Prioritize overdue quotes, filter by pickup status and copy references from the mobile-friendly inbox.

= 0.1.0 =
* First single-site release for WPForms with quote references, mail diagnostics, a paid pickup inbox and guided Stripe onboarding.

== Upgrade Notice ==

= 0.2.4 =
Adds 1-click Gmail search and Outlook lookup links for opaque quote references, hardens upgrade recovery and local API override checks, and clarifies external service and AI / MCP pairing disclosures.
