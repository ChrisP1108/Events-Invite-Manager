# Events Invite Manager

A WordPress plugin for managing private event invitations, grouped RSVPs, attendee registration, venue and lodging assignments, a global food & beverage menu library with vendor linkage, a gifts & registry system, an invitee messaging system, a guest request workflow, budget tracking, newsletter posts, a unified category taxonomy, and automated email workflows — built for events where a curated guest list and QR code RSVP flow are required.

---

## Features

### Vendor Library
A centralised global library of vendors — caterers, photographers, venues, florists, and any other service provider. Vendors are created once and referenced from both food & beverage menu items and budget line items. Each record stores company name, street address, email address, phone number, and free-text notes. The Vendors admin table supports AJAX live search with a **column-filter dropdown** (Company, Email, Phone, Notes) and sortable columns. Vendors can be tagged with **categories**.

### Categories & Taxonomy
A unified category taxonomy that spans every entity in the plugin. Categories support one level of parent → child hierarchy and can be assigned to events, invitees, connection groups, locations, food & beverage items, budget plans, budget items, vendors, gifts, and newsletters — all from the add or edit form for that entity. Every list table in the plugin shows a **Categories column** where assigned categories appear as teal chip links; clicking a chip opens the category editor directly. In the category picker widget on edit forms, each chip label is also a clickable link to the category editor, while the × button still removes the assignment.

### Location Library
A centralised library of reusable locations (venues, hotels, Airbnbs, etc.) maintained independently of any specific event. Locations are created once and selected by name across as many events as needed via a live autocomplete search field. The Locations admin table supports AJAX live search with a **column-filter dropdown** (Name, Type, Lodging, Address, Used In) and sortable columns. Free-text entries are not allowed — every venue or lodging assignment must reference a validated library entry.

Each location can be marked as offering **lodging** (`has_lodging`), which makes it available in the lodging autocomplete on event forms. An optional **booking URL** can be attached so invitees can access the reservation page directly from the RSVP experience.

Each location also supports an optional **thumbnail image** selected from the WordPress Media Library. The thumbnail is shown in the Locations list table's Image column, and wherever the location appears on an event edit screen — in the Venue/Location tab and in the Lodging tab's location list.

An optional **description** field is available on each location for free-text notes or details visible to admins. This field is stored in the database but not surfaced to invitees.

### Food & Beverages Library
A global library of food and beverage menu items, managed from the dedicated **Food & Beverages** admin page. The page displays two independent scrollable tables — one for food, one for beverages — each with its own AJAX live search and column-filter dropdown. Items are created once and assigned to individual events; the same item can be reused across multiple events.

Each item has a **label** (required), optional **description**, an optional **vendor** linked from the vendor library via an autocomplete picker, an optional per-person **price** (used in budget calculations), and a **categories** assignment. Categories can be assigned both when creating an item inline and on the standalone edit screen.

### Events
Create and manage events with full details: name, description, date, start and end time, time zone, optional **Save the Date calendar span** for all-day destination/weekend holds, RSVP start/deadline windows, linked WordPress RSVP page, **Before RSVP Start Page** (shown to guests who visit before RSVPs open), **After RSVP Deadline Page** (shown to first-time RSVP attempts after the deadline), and an optional **maximum invitee cap**. A calendar view in the admin shows all dated events at a glance with month navigation and a jump-to-event dropdown.

Below the calendar, the events list supports **AJAX live search** with a **column-filter dropdown** (Name, Description), sortable columns (Name, Date/Time), and pagination — filtering and sorting happen without a page reload.

The event **edit screen uses a tabbed interface** with ten tabs — Details, Venue/Location, Invite Email, QR Code & RSVP, Lodging, Food & Beverage, Gifts & Registry, Invited Invitees, Messages, and Child Events — so each concern has its own dedicated panel. The active tab is persisted via `localStorage` and restored via URL hash after redirect actions.

### Child Events
Events can be linked in a **parent → child** relationship — for example a wedding ceremony (parent) with a rehearsal dinner and reception (children). Everyone invited to the parent automatically becomes eligible to RSVP for each child event too, while their RSVP status, food/beverage selections, lodging, dietary notes, and seating remain **entirely independent per event** — attending the ceremony and reception but declining the rehearsal dinner is a normal, supported case.

Child events share the **parent's single QR code and confirmation code** — there's no separate invite email or QR code to manage per child. A scanned code (or manually entered confirmation code) authorizes the whole family of events; the frontend RSVP form calls the same `GET /rsvp` / `POST /register` endpoints once per event, passing an optional `event_id` for each child.

Child event membership is **strictly inherited and read-only** — invitees, groups, member order, and QR/invite generation are managed only from the parent; a child event's own Invited Invitees tab shows a read-only notice instead of add/remove controls. On the parent's new **Child Events** tab, admins can:

- **Link** an existing standalone event as a child (only events with no parent, no children of their own, and no invitees yet are eligible)
- **Unlink** a child back to a standalone event — blocked while anyone has already responded to it, made a food/lodging/seating selection, or left shared RSVP/lodging notes on it, so a live RSVP is never silently discarded
- **Reorder** children for display purposes
- **Resync Guest List to Children** — an explicit, manually-triggered repair: diffs each child's inherited guest list against its parent's current membership and fixes any drift (adds members the parent has gained, removes members the parent has lost — only while that person is still fully untouched on the child — and corrects a mismatched primary invitee or display order), materializing the child group from scratch if it's missing entirely. This is the only path that can create or repair these records outside of a live parent-side mutation, so a read request can never write to the database.

Every parent-to-child sync runs inside its own transaction and is checked end-to-end — if any step fails, the whole change (including the parent's own edit) rolls back rather than leaving the parent and its children out of sync, and the admin sees an error with a pointer to Resync rather than a false success message.

On the invitee dashboard, a parent event's bundle (including its children) stays visible as upcoming for as long as **any** of its children haven't ended yet — so a reception that runs later than the ceremony doesn't disappear from the dashboard just because the ceremony itself is over.

Guardrails: only one hierarchy level is supported (no grandchildren); deleting a parent is blocked while it still has linked children (enforced by the `Event` model itself, not just the admin page); removing someone from the parent, or deleting an entire invitation group, is blocked (not partially applied) whenever doing so would discard a child event's existing RSVP/food/lodging/seating/notes data. Messages belong to the parent invitation (a child event's ID is accepted and mapped to the parent's conversation); the registry and newsletters are linked per event.

**Invitation-wide completion.** An invitation is complete only when the parent **and every child event** it is authorised for are complete by their own rules (everyone answered; attending guests have every required menu and lodging choice). `RsvpBundle::isComplete()` (`EventsInviteManager\Services`, built by `RsvpBundleResolver`) is the single definition: the QR redirect handler, `GET /dashboard`, `/newsletters`, `/registry`, the combined endpoint and the theme all use it, and `GET /rsvp` / `POST /register` responses carry it as an additive `bundle` summary (`is_complete`, `next_action`, `incomplete_event_ids`, `dashboard_url`, `rsvp_url`). A child whose inherited group is missing (sync incomplete) is reported as unavailable and doesn't block completion.

### Combined RSVP (`/rsvp-bundle`)
`GET /wp-json/eim/v1/rsvp-bundle` returns a whole invitation — the parent and its children — in one payload: every person, every event with its access state (`open`, `not-open`, `closed`, `attendance-locked`), per-person answers, menu and lodging options, each person's anticipated arrival, the invitation-wide note, length `limits`, the allowed `arrival_window`, and a `revision` token. Contact details are not included.

In the combined RSVP every child event follows the **parent's RSVP start and deadline** (`RsvpBundle::accessFor()`), so the whole invitation opens and closes together; the child's own window still applies to the single-event endpoints.

`POST /wp-json/eim/v1/rsvp-bundle` saves the whole invitation in **one transaction**: it locks the family's invitation groups, validates everything (authorisation, people on the invitation, each event's RSVP window and attendance lock, required menu choices for attending guests, lodging for attending guests of lodging events, valid options for that event, arrival dates within the window, length limits), writes, re-reads and verifies what it wrote, then commits — or rolls back and changes nothing. A stale `expected_revision` is refused with 409 so one guest can't silently overwrite another's answers. Members omitted from an event keep their answer; a pending member is never declined implicitly. The response reports `was_complete` and `newly_completed` (computed inside the lock) so a front end can run a one-time completion action. Writes are throttled per code (30/hour).

### Anticipated Arrival
Each person attending any event on an invitation can give an optional anticipated **first arrival** for the event family (the weekend, not each event): a date, a date and time, or "not sure yet". It is stored once per person per parent invitation group (`eim_rsvp_arrivals`, schema v48) and shared by the parent and all children; it never carries over to an unrelated invitation. Dates/times are local to the family's time zone (stored with the row). It is shown in the guest dashboard payload, the Invited Invitees table, the RSVP Details modal, and the event CSV/JSON exports (`Anticipated Arrival`, `Arrival Date`, `Arrival Time`, `Arrival Time Zone`). It is required for everyone attending something (a date, a date and time, or "not sure yet"), cleared when the person attends nothing, and removed with the person or invitation.

### Per-person stays
Where each person attending anything will stay is also collected once per person per parent invitation (`eim_rsvp_stays`, schema v49), chosen from the lodging options of the family's lodging event (the parent when it offers lodging, otherwise the first child that does): a listed option, Other (with details) or Prefer not to disclose. People on one invitation can stay in different places, and someone attending only a child event is asked too. It is required for everyone attending something when lodging is offered. For people attending the lodging event the choice is mirrored onto that event's member lodging columns (so EIM's lodging step, the Lodging column and existing exports agree), and the group's lodging notes summarise any "Other" details. Admin views show **Staying At** per person; exports add a `Staying At` column / `staying_at` field.

### Venue Assignment
Each event can have a single venue selected from the location library. Typing in the venue field triggers a live search and shows matching locations with their addresses. Selecting a location auto-fills the hidden address fields and displays the formatted address below the input as read-only confirmation text.

### Lodging Locations
Events can offer multiple lodging options to invitees, each selected from library entries with `has_lodging` enabled. Lodging assignments are stored in a dedicated pivot table (`eim_event_lodging`) and exposed via the REST API. Invitees can select a lodging option, choose "Other," or mark their preference as undisclosed. Lodging is stored as a shared group-wide choice rather than per-member.

Each lodging assignment on an event can also carry **event-specific notes** — a free-text field unique to that event/location pairing. Notes are entered inline on the event's Lodging tab and saved automatically via AJAX. They are included in the REST API's lodging payload so the frontend can display them alongside the location details when invitees choose their lodging.

### Food & Beverage Options (per event)
When **food options** and/or **beverage options** are enabled on an event, the event edit screen presents an autocomplete search that pulls from the global menu item library. Selected items are stored in the `eim_event_menu_items` pivot table. These options are returned by the RSVP REST API and can be selected per invitee during registration (stored as `food_option_id` and `beverage_option_id` on each group member). When both food and beverage options are enabled, their assignment tables are displayed **side-by-side** in a two-column grid.

### Gifts & Registry
A full gifts and registry system, managed from the **Gifts & Registry** admin tab. Each gift has a name, description, price, optional website URL, and an optional image. Gifts are global library items — created once and linked to one or more events. The event edit screen's **Gifts & Registry** tab lets admins assign gifts from the global library to that event. From the RSVP dashboard, invitees can view the registry and mark gifts as purchased. Purchase records track which invitation group claimed the gift, and only the claiming group can unmark it.

The Gifts admin table supports AJAX live search, sortable columns, and bulk operations.

These are **local gifts**: the plugin stores them, and guests mark them purchased on the site. Gifts imported from MyRegistry (below) work differently: MyRegistry tracks their purchases, and nothing on this site changes them.

### MyRegistry Integrations (read-only import)
**Gifts & Registry → API Integrations** imports a public MyRegistry registry and shows guests the gifts that are still needed. The import only reads. It never adds, edits, deletes, buys, or marks a gift purchased on MyRegistry; guests buy on MyRegistry itself.

**Setting one up**
1. Click **Add MyRegistry Integration**. Enter a display name and the registry's public URL, e.g. `https://www.myregistry.com/wedding-registry/some-couple-city/5548078`. The numeric registry ID is taken from the URL and checked. A registry that is already set up is refused.
2. Choose the events it belongs to. Assignments are many-to-many, and you can also set them from an event's **Gifts & Registry** tab. Nothing is assigned automatically.
3. Choose how often to refresh: **hourly** (the default) or **every 30 minutes**.
4. On each event's **Gifts & Registry** tab, decide whether the event's **local gifts are also shown** next to the imported ones. They are off by default for an event with an enabled integration. Events without an integration keep their local registry exactly as before.

The integration list shows each registry's status, last attempt, last success, next run, the error (if any), snapshot age, and product counts. **Sync now** queues a refresh: it runs in WP-Cron and can be repeated after a two-minute cooldown. **View items** lists every cached product, purchased and unavailable ones included. That table is searchable, sortable, paginated and filterable by status, category and store, including an "Uncategorized" filter. Each item has an **Edit details** link and an **Open on MyRegistry** link. Product counts (rows) and unit counts (quantities) are reported separately. Upstream fields are read-only.

**Your own details for imported gifts.** MyRegistry's response has no product description, and its `notes` field holds the registry owner's private notes, which are never shown. Each imported gift can be given a site description, plus categories from the shared category library (bulk assign or remove from the items table). These are stored apart from the imported data, keyed by registry ID and gift ID, so they survive every sync. A gift that disappears from MyRegistry keeps its details for 180 days in case it returns, then they are removed.

**What guests see.** Only gifts that can still be bought: available and partially purchased products with a remaining quantity (`desired − received`, never below 0) and a trusted MyRegistry purchase link. Fully purchased and unavailable products are hidden. So are products whose data contradicts itself (e.g. marked purchased with units still needed, or a purchase link for a different gift): they are marked **Needs review** for admins. The dashboard's **Registry** tab shows cards with the photo, title, store, price (with the regular price when MyRegistry reports a lower sale price), the site description, "N still needed", and a **Purchase gift** button. The button opens MyRegistry's purchase page in a new tab, with no opener and no referrer. Guests can search, filter by price range, category and store, sort, and page through 10 gifts at a time; all of that happens in the browser on already-loaded data. A gift reached through several events is listed once (by registry and gift ID, never by title). Out-of-date or missing data is reported to guests rather than hidden.

**How it reads MyRegistry.** The server talks to MyRegistry's MCP server (`https://mcp.myregistry.com/mcp/v2`, Streamable HTTP, protocol `2025-11-25`) through the WordPress HTTP API, with TLS verification, per-request timeouts, a 40-second total budget, a 2 MB response limit and controlled redirects. The conversation is `initialize` → `notifications/initialized` → `tools/call list_gifts_registry {"registryId": <integer>}`, without filters, so the list is complete. The gifts are read from `result.structuredContent.data.gifts`; the human-readable text and the widget template are never read. Both SSE and plain JSON answers, session IDs, protocol negotiation and one re-initialisation after an expired session are handled. Anonymous read access to the registry was verified on 2026-12-23, so no API key is needed. A registry that needs a visitor password reports `access_denied`; the plugin does not send passwords.

*Documentation vs. the live server (checked 2026-12-23):* MyRegistry's MCP guide shows `registry_id` as a string (`"reg_104820"`) and documents no output schema. The live `tools/list` schema takes `registryId` as an integer, and the live response nests the data under `structuredContent.data`. The plugin follows the live schema. The live data also includes an undocumented optional `salePrice`, which is used when it is lower than `price`.

**Storage.** Everything lives in non-autoloaded options named `eim_registry_*`: configuration (`eim_registry_integrations`), per-event switches (`eim_registry_event_settings`), one snapshot and one status per integration, per-registry gift details, and per-integration sync leases. A snapshot records its schema version, registry ID, sync time and totals. It is replaced only after the whole response has been validated: missing or malformed gift lists, filtered results, a response for another registry, duplicate gift IDs and badly typed gifts are all rejected. A valid empty list is accepted. On any failure the previous snapshot stays in place and keeps being served. Data older than three refresh intervals is flagged to guests as possibly out of date.

**Scheduling and retries.** Each enabled integration has one recurring `eim_registry_sync` event (staggered so registries don't all run at once), and queued or retry runs use `eim_registry_sync_once`. Activation and upgrades reconcile the schedule without contacting MyRegistry. Disabling, deleting and deactivating remove the events. Transient failures retry with exponential backoff (5, 10, 20, 40, then 60 minutes, at most five times). An HTTP `Retry-After` is honoured for up to six hours, and manual syncs wait for it too. Nothing sleeps. Each integration has its own status, retry and lock, so one failing registry doesn't affect another. Runs are serialised by a database lease (atomic insert, compare-and-swap takeover after expiry, owner-checked release). Snapshot writes are fenced by the lease's generation, so a worker that stalled past its lease can't overwrite newer data.

**WP-Cron needs traffic.** WP-Cron only runs when the site gets visits. For dependable refreshes on a quiet site, trigger it from the host instead, e.g. `*/15 * * * * curl -s https://example.com/wp-cron.php?doing_wp_cron > /dev/null` (optionally with `define('DISABLE_WP_CRON', true);`).

**Deactivation and uninstall.** Deactivating removes the cron events and keeps all configuration and data. Deleting the plugin runs `uninstall.php`, which removes only the `eim_registry_*` options and the registry cron events. Every other table and option is left as before.

**Limitations**
- Cash gifts and linked registries are not shown. Their counts appear as warnings in the admin.
- The site can only be as complete and current as MyRegistry's answer and the last sync. A gift bought moments ago may still show until the next refresh, and MyRegistry's own page is the authority.
- Guest access follows the invitation's QR code. `QrCode::cleanupForPastEvents` deletes a code once the code's own event has ended, and it does not wait for later-ending child events (for example, an evening reception after the ceremony). So guests can lose dashboard and registry access after the ceremony ends, even though child events continue. The expiry rules are unchanged by this feature.

### Invitee Messaging
A conversation thread system between invitees and the admin, one thread per invitation (the parent event's invitation group). It works for couples and families with a connection group and for individual invitees without one — no artificial connection group is needed. The thread is always resolved on the server from the confirmation code, so one code can't read another invitation's conversation. Invitees send messages through the frontend REST API; admins read and reply from the **Messages** admin tab (the **From** column names the connection group, or the individual for an individual invitation) and from an event's **Messages** tab (one row per invitation). Admin replies are flagged as `is_admin_reply` and are always marked read. Unread message counts are surfaced in the admin list so nothing is missed. Messages written before schema v48 were threaded by connection group only; the upgrade assigns them to their invitation when that is unambiguous, and any that can't be assigned stay visible in their connection group's thread.

### Event Notes
A **Notes** tab on each event's edit screen holds private planning notes (administrators only; never returned by the REST API). Each note is plain text with line breaks, can be tagged with categories from the shared category library, can have **files** attached (PDF quotes, contracts, receipts or images from the Media Library — see [File Attachments](#file-attachments)), and records when it was added (and by whom) and when it was last edited. Notes can be edited or deleted one at a time, or deleted in bulk.

- On a **master (parent) event**, the add/edit form asks which event the note is about: the master event or one of its child events. The tab then shows two lists: **Notes for the master event**, and **Child Event Notes** (every child event's notes) with a **Filter by Child Event** dropdown.
- A child event or a standalone event shows a single list of its own notes.
- Each list has the shared search bar ("search in" Note, Child Event or Categories), a **Filter by Category** dropdown (a parent category also matches its sub-categories), sortable columns (Note, Child Event, Categories, Created, Edited), pagination and bulk delete.
- Each list has its own **Export to CSV / JSON** buttons, which export the notes matching that list's current search and filters.
- Deleting an event deletes its notes. Notes are stored in `eim_event_notes` (schema v47; timestamps in UTC), their categories in `eim_category_map` and their files in `eim_attachment_map`, both with `entity_type = 'event_note'`.

### File Attachments
Budget items and event notes have a **Files** field on their add/edit forms. **Add Files** opens the WordPress Media Library (any file type, several at once, and new uploads are allowed), so a quote PDF, a signed contract, a receipt or extra photos can sit next to the record they belong to. Attached files show as a list with a thumbnail (images) or icon (PDFs and other files), can be reordered with ↑/↓ and removed. List tables show them as paperclip links under the label or note text, opening in a new tab, and the budget and notes exports include them.

- Budget files belong to the **global library item**, like its notes and image, so every budget plan that uses the item shows the same files. Picking a library item on a plan's Add Line Item form brings its files along.
- Only the link is stored (`eim_attachment_map`, schema v50, `entity_type` `budget_item` or `event_note`). Removing a file from a record, or deleting the record, never deletes the file from the Media Library; deleting the file from the Media Library removes it from every record.
- Models: `FileAttachment` (`sync()`, `idsFor()`, `describe()`); form field and row links: `AbstractAdminPage::filesFieldMarkup()` / `fileLinksMarkup()`; script: `assets/js/admin-file-attachments.js`.

### Requested Invitee Add-Ons
An invitation that has been given the option can ask for one more guest through `/request-guest`, with that guest's RSVP answers (events, arrival, dietary needs, meals, stay). Only the name is required; an email, phone number, photo and postal address can be added. Requests wait for review in the **Requested Add-Ons** admin tab, which shows how many are waiting.

- **View** opens the request with the answers, the photo (it links to the full size) and the note to the hosts. The name, email, phone and address can be corrected before deciding; an email is optional.
- **Approve** creates the invitee, adds them to the connection group (when the invitation has one), the parent event's invitation group and every child event's, and saves their answers as their RSVP, all in one transaction. The contact details and photo go onto the invitee's profile; when the email matches an existing invitee, that profile only gains what it was missing. The invitation stays complete, so nobody is sent back to the RSVP form. An approval is refused, with the reason, when the event is full, the email belongs to another invitee, the person is already invited, or an answer no longer fits (for example a hotel that has been taken off the list).
- **Deny** keeps the request with that status. A guest can cancel their own request while it's waiting. Only waiting requests can be approved, denied or cancelled.
- **Who can ask:** the **Additional Guest** column in the parent event's Invited Invitees list has an On/Off switch per invitation (`allow_guest_requests`). It's off by default; schema v53 also switched off the invitations that v52 had on. The column can be sorted and searched ("on", "off"). Only invitations with it on see the section on their dashboard. After switching it off, an invitation that already has a request still sees what became of it.
- **Photos** are never kept as they arrived: `GuestRequestPhoto` redraws the picture as a new JPEG (at most 1,200 px, no hidden data such as the place it was taken) and stores it as a *private* Media Library item with a random file name. It's deleted when the guest cancels or the request is deleted, unless an invitee has it by then. Needs PHP's GD extension; without it the form doesn't offer a photo.
- **Email notice:** a message goes to the addresses set on the Requested Add-Ons tab (option `eim_guest_request_notice_email`, comma-separated; the site's admin email when blank) for each new request.
- Classes: `Api\GuestRequestController`, `Models\RequestedInviteeAddOn`, `Services\GuestRequestAnswers` (validates, stores and applies the answers through `RsvpBundleWriter`, the combined RSVP's own rules), `Services\GuestRequestPhoto`, `Services\GuestRequestNotice`, `Admin\RendersGuestRequests` (shared popup).

### Invitees
Add and manage invitees globally, each with a first name and last name (required), and optional email address, phone number, and postal address. The Invitees admin table supports AJAX live search with a **column-filter dropdown** (First Name, Last Name, Email, Phone, Invited Events, Connection Groups), sortable columns, event tags, connection group tags, and a **Categories column** showing assigned category chips. A **Has Address** column shows `True`/`False` based on whether street address, city, state, and zip code are all filled in — click-sortable like every other column.

Invitees without an email address on file can still be added to events and invitation groups; sending an invite to a group whose primary invitee has no email is skipped automatically with a clear admin notice rather than failing.

### Connection Groups
Create reusable groups of related invitees — couples, families, households, or custom groupings. These groups are independent of any one event and appear as checkbox suggestions when adding invitees to an event. The Connection Groups page supports the shared live search bar with a **column-filter dropdown** (Name, Type, Members, Invited To). The **Invited To** column shows which events each group has been invited to as clickable event tags. A **Categories column** shows assigned category chips.

Members within a connection group can be **manually reordered** by dragging rows on the group's edit screen — a drag handle and position number appear whenever a group has more than one member. This order determines the sequence names are listed in wherever the group is used, most notably the `{{ group_names }}` email tag. When invitees from a connection group are added to an event, their order carries over automatically to the resulting invitation group as the default; from there it can be independently fine-tuned per event (see **Invited Invitees** below).

### Email Invites
From an event edit screen, add existing invitees to that event. When a selected invitee belongs to connection groups, connected people appear as checkboxes so the admin can include them in one invitation group. One invite email is sent per invitation group to the primary invitee, who can RSVP for everyone in the group. Email subject lines and body content are fully customisable using template tags, including `{{ qr_code }}`, `{{ invite_url }}`, and group-aware tags. If a group's primary invitee has no email address on file, that group is skipped automatically (individually or as part of **Send All Unsent Invites**) with a clear admin notice rather than a failed send.

### QR Code RSVP
When an invite is sent, a unique 16-character confirmation code is generated for the invitation group and matching SVG/PNG QR codes are produced in the WordPress uploads directory (`wp-uploads/eim-qr-codes/event_{event_id}_group_{group_id}/`). The QR code encodes a URL of the form `{domain}/?eim_confirmation={code}`, and the embedded email image is wrapped in a link to the same URL so it's clickable directly from the inbox, not just scannable. When scanned, the plugin intercepts the request via `template_redirect` and forwards the visitor to the configured RSVP page, or to the configured before-start page when RSVP has not opened yet. The RSVP API drives a multi-step flow: `rsvp_form` → `menu_required` → `lodging_required` → `dashboard_redirect`, with each step gated by the event's configuration. The `next_action` field in every response tells the frontend exactly what to present next. RSVP submissions before the configured start or after the configured deadline are rejected. QR codes are automatically removed from disk and the database when their invitation group is deleted.

**QR Code Domain** — a site-wide setting on the Invited Invitees tab, directly above the Generate/Delete All QR Codes buttons, controls which domain `{domain}` resolves to above. By default it follows the current site's `home_url()`, but it can be pinned to a fixed custom domain instead — useful for local/staging environments (e.g. Local WP) that need to generate QR codes encoding the live production domain rather than the local one. Changing this setting only affects newly generated QR codes; use **Delete All QR Codes** followed by **Generate All QR Codes** on an event to re-encode its existing codes with the new domain.

### Invited Invitees — search & sort
The **Invited Invitees** list on every event edit screen supports AJAX live search with a **column-filter dropdown** (Group Members, Email, Invite Sent, Registered) and sortable column headers (Group Members, Email, Has Address, Invite Sent, Registered). Sorting and filtering occur without a page reload; both operate simultaneously.

A **Has Address** column is displayed between Email (Primary) and Invite Sent, showing `True`/`False` for whether the group's **primary invitee** has a complete postal address (street address, city, state, and zip code all filled in) — the same check used on the global Invitees list, just scoped to the primary recipient of each group.

A **Confirmation Code** column is displayed between the Registered and RSVP Notes columns, showing each invitation group's unique 16-character QR confirmation code at a glance — useful for cross-referencing exports or diagnosing RSVP issues without opening the export.

### Invitation Group Member Ordering
Each group member's display order — shown as a `#N` badge before their name — controls the sequence names appear in the `{{ group_names }}` email tag and everywhere else the group's members are listed (the guest-facing RSVP/dashboard pages, CSV/JSON exports). New groups default to whatever order the members held in their shared connection group; members added without a connection-group relationship append to the end. To adjust the order for one event without affecting the connection group, open a member's dropdown from their name tag and choose **Change Order Number** — it opens an inline position field that saves via AJAX and instantly renumbers the rest of the group, with no page reload.

### Seating Assignments
Each invitation group row on the Invited Invitees table has an expandable accordion (▶) revealing a per-member seat input — type a value like "Table 5, Seat 2" and it saves automatically via AJAX as you tab away or press Enter, no page reload. Below the main table, a flat **Seating Assignments** section lists every member across the whole event who has a seat assigned, with its own live search and sortable columns (First Name, Last Name, Email, Phone, Connection Group, Seat) so a caterer or venue coordinator can see the full seating chart at a glance without expanding each group individually.

### Newsletters
A **Newsletters** tab provides a full editorial workspace for newsletter posts intended for email blasts and website display. Each newsletter has a **title**, rich HTML **content** (authored in the WordPress TinyMCE editor), **status** (Draft or Published), and a **publish date**. Newsletters support:

- **Many-to-many event association** — link a newsletter to one or more events; events appear as clickable tags in the list table.
- **Managed categories and tags** — a taxonomy-style system where categories and tags are maintained from a collapsible inline panel on the list page. Categories use a checkbox picker on the edit form; tags use the same.
- **AJAX live search** with a column-filter dropdown (Title, Events, Categories, Tags, Status) and sortable columns for all fields.
- **Content preview** — a "Preview Content" button below the editor renders the newsletter HTML in an isolated `<iframe>` so admin CSS cannot interfere. On desktop the preview opens **side-by-side** with the editor; on tablet and mobile it stacks below. Closing the preview returns the editor to full width. The preview **live-refreshes 1 second after typing stops** (debounced, covers both TinyMCE visual mode and raw HTML text mode).

### Budget Items Library
A **Budget Line Items** tab holds a reusable global library of budget items — separate from any one plan — each with a label, an optional linked vendor, unit cost, notes, an image, and **files** (invoices, estimates, contracts, receipts, extra images — see [File Attachments](#file-attachments)). Files belong to the library item, so every plan that uses it shows them. Items are created once here and then added to individual budget plans' line-item tables, the same relationship the Food & Beverages library has to per-event menu assignments. The library table supports AJAX live search, sortable columns, and a **Categories column**.

### Budget
A **Budget** tab provides financial planning and tracking across one or more events. Budget plans contain:

- **Plan details** — name, description, target total amount, and currency.
- **Event associations** — a plan can span multiple events (many-to-many).
- **Line items** — each item has a label, vendor name (from the vendor library), quantity (fixed or per-attending-guest), unit cost, optional total override, amount paid, free-text notes, an image, and attached files (shown as paperclip links under the label). Line items can be linked to existing menu items or budget entries via `source_type` / `source_id`. Drag-to-reorder is supported on the line-items table.
- **Summaries** — estimated total, total paid, and remaining balance are computed and displayed in a totals row.
- The budget plan list supports AJAX live search, sortable columns, and a **Categories column** showing assigned category chips.

### Data Exports
Both events and budget plans can be exported directly from the admin in two formats. Export buttons appear above the tab navigation on each event and budget plan edit screen — no separate page needed.

**Event export** includes:
- **Event details** — name, description, start/end date & time, timezone, optional Save the Date calendar span, RSVP start/deadline, max invitees, venue name and address
- **Invited invitees** — one row per group member with group ID, QR confirmation code, QR image URL, is-primary flag, full contact details (name, email, phone, address), RSVP status, registration timestamp, food and beverage selections, dietary notes, lodging selection, and the invitation's RSVP note (on every row of the invitation, in child events too)
- **Messages** — every invitee message and admin reply for the event, with group ID, confirmation code, direction (invitee/admin), message text, read status, and timestamp
- **Registry: claimed items** — gift name, description, price, the purchasing group's ID and confirmation code, and purchase timestamp
- **Registry: available items** — all unclaimed gifts with name, description, price, and website URL
- **Notes** — every note about the event and, for a master event, its child events, with event, event type (master/child), note text, categories, attached files, created and last-edited timestamps (ISO 8601), and author

**Budget plan export** includes:
- **Plan details** — name, description, currency, target amount, estimated total, amount paid, and remaining balance, plus linked event names
- **Vendors** — a deduplicated list of every vendor referenced by the plan's line items, each with their database ID, company name, contact name, email, phone, and website URL
- **Line items** — label, `vendor_id` (referencing the vendors section), vendor name, quantity, quantity mode, unit cost, total override, estimated cost, paid amount, remaining balance, payment deadline, notes, and attached files (CSV: one URL per line in a `Files` column; JSON: a `files` array with attachment ID, title, filename, MIME type and URL)

**CSV format** — multi-section document with a clearly labelled `SECTION` header row before each data block, suitable for opening in Excel or Google Sheets.

**JSON format** — fully structured document with nested objects and arrays; line items include a `vendor_id` key that references the top-level `vendors` array by the vendor's database ID.

### Contextual search bars
All list tables use a shared search control that includes a text input and a column-filter dropdown. The search bar is only displayed when there is at least one item in the list. When a search returns no results it shows "No results found based upon search criteria." rather than the empty-state message.

### `eim_change` WordPress Action Hook
Every create, edit, and delete operation across all plugin entities fires the `eim_change` WordPress action, allowing site-specific snippets to react to plugin data changes without modifying the plugin's files.

```php
add_action('eim_change', function (\EventsInviteManager\Hooks\EimChangeEvent $event): void {
    // $event->type        Entity type, e.g. EimChangeEvent::TYPE_EVENT
    // $event->change_type One of ADDED, EDITED, or DELETED
    // $event->data        The affected model object
});
```

**Mental model:** admin save, REST write, or delete action → database write succeeds → the plugin dispatches `EimChangeEvent` → your listener runs.

**Type constants** (`EimChangeEvent::TYPE_*`): `event`, `invitee`, `requested_add_on`, `message`, `connection_group`, `location`, `menu_item`, `budget_plan`, `budget_line_item`, `vendor`, `newsletter`, `category`, `gift`, `event_note`.

**Change type constants** (`EimChangeEvent::ADDED`, `EimChangeEvent::EDITED`, `EimChangeEvent::DELETED`).

The hook lives in `EventsInviteManager\Hooks\EimChangeEvent` and fires only on successful writes — failed DB operations never dispatch it. For delete operations, `$event->data` contains the record snapshot captured immediately before deletion.

**Example: log invitee profile changes**

Place code like this in a small site-specific plugin, an MU plugin, or your theme's `functions.php`. The example listens only for invitee creates/edits/deletes, then logs the affected invitee ID, name, and email.

```php
use EventsInviteManager\Hooks\EimChangeEvent;

add_action('eim_change', static function (EimChangeEvent $event): void {
    if ($event->type !== EimChangeEvent::TYPE_INVITEE) {
        return;
    }

    $invitee = $event->data;

    if (!is_object($invitee)) {
        return;
    }

    $name = trim(($invitee->firstName ?? '') . ' ' . ($invitee->lastName ?? ''));

    error_log(sprintf(
        'EIM invitee %s: #%d %s <%s>',
        $event->change_type,
        $invitee->id ?? 0,
        $name !== '' ? $name : 'Unknown invitee',
        $invitee->email ?? ''
    ));
});
```

To narrow the listener further, check both `$event->type` and `$event->change_type`, for example `EimChangeEvent::TYPE_EVENT` plus `EimChangeEvent::EDITED` to run only after event edits.

### REST API
JSON endpoints powering the front-end RSVP experience, invitee dashboard, registry, messaging, and guest-request features:

| Method | Endpoint | Description |
|--------|----------|-------------|
| `GET`  | `/wp-json/eim/v1/rsvp`              | Loads the current RSVP flow state — event details, food/beverage options, lodging, all group members, the `next_action` step, and a `child_events` summary. Accepts an optional `event_id` to load a linked child event using the same confirmation code |
| `POST` | `/wp-json/eim/v1/register`          | Submits RSVP status, food/beverage selections, dietary notes, and lodging choice for the invitation group. Accepts an optional `event_id` to register for a linked child event using the same confirmation code |
| `GET`  | `/wp-json/eim/v1/dashboard`         | Returns all upcoming registered events for the invitation group, with RSVP details, newsletters, and registry per event, plus a combined top-level `registry` |
| `GET`  | `/wp-json/eim/v1/newsletters`       | Returns published newsletters for all events the group is registered for; supports single-newsletter detail view |
| `GET`  | `/wp-json/eim/v1/registry`          | Returns registry gifts (local gifts, plus imported MyRegistry gifts guests can still buy) for all complete, upcoming events accessible from the QR code |
| `POST` | `/wp-json/eim/v1/registry/purchase` | Marks or unmarks a **local** registry gift as purchased by the invitation group (imported MyRegistry gifts are bought on MyRegistry) |
| `GET`  | `/wp-json/eim/v1/request-guest`     | The invitation's additional guest requests, whether another can be sent, and the form for it |
| `POST` | `/wp-json/eim/v1/request-guest`     | Requests an additional guest, with their RSVP answers, for an admin to approve |
| `POST` | `/wp-json/eim/v1/request-guest/cancel` | Cancels a request that is still waiting |
| `GET`  | `/wp-json/eim/v1/messages`          | Returns the invitation's conversation thread (`event_id` optional) |
| `POST` | `/wp-json/eim/v1/messages`          | Sends a new message from the invitee to the hosts (`event_id` optional) |
| `GET`  | `/wp-json/eim/v1/rsvp-bundle`       | The whole invitation (parent + children): people, per-event answers, options, arrivals, access, revision |
| `POST` | `/wp-json/eim/v1/rsvp-bundle`       | Saves the whole invitation in one verified transaction |

### Add to Calendar Shortcode
A `[eim_calendar_links]` shortcode that renders "Add to Calendar" buttons on any WordPress page. It reads the `?eim_confirmation` query parameter from the URL, looks up the matching event, and generates calendar links for Google Calendar, Apple iCal, and Outlook. By default it uses the event's timed start/end datetime; it can also render an all-day Save the Date span for destination weekends or output both sets. Requires the `spatie/calendar-links` Composer package.

**Attributes**

| Attribute | Default | Description |
|-----------|---------|-------------|
| `styled` | `true` | Set to `false` to suppress the bundled stylesheet. CSS class names are always emitted so custom styles can target them. |
| `includes` | `google,ical,outlook` | Comma-separated list of calendar types to render. Accepted values: `google`, `ical`, `outlook`. |
| `mode` | `event` | Calendar data to render. Accepted values: `event` (timed event start/end), `save_the_date` (optional all-day span from the event Details tab), or `both`. |

**Examples**

```
[eim_calendar_links]
[eim_calendar_links includes="google,ical"]
[eim_calendar_links includes="outlook"]
[eim_calendar_links styled="false"]
[eim_calendar_links mode="save_the_date"]
[eim_calendar_links mode="both"]
```

The shortcode outputs nothing when no valid confirmation code is in the URL. `mode="event"` requires an event start datetime; `mode="save_the_date"` requires a Save the Date span start date.

### Admin Calendar
The events list includes a monthly calendar grid. Events with a date appear as linked blocks on their respective days. Month navigation arrows and a jump-to-event dropdown are provided for quick navigation.

---

## Requirements

| Requirement | Minimum version |
|-------------|-----------------|
| PHP         | 8.1             |
| WordPress   | 5.9             |

---

## Installation

1. Upload the `events-invite-manager` directory to `/wp-content/plugins/`.
2. Activate the plugin through **Plugins → Installed Plugins** in the WordPress admin.
3. On activation, the plugin automatically creates all required database tables using `dbDelta` (see **Database Tables** below). Tables are created idempotently on every plugin load — no manual migration steps are needed.
4. Deactivating the plugin **preserves all data**. Tables are only removed by uninstalling or deleting the plugin manually.

---

## Getting Started

### 1 — Build your location library

Navigate to **Events Invite Manager → Locations** and add every venue, hotel, and lodging option you plan to use. At minimum, add the event venue.

Each location has:
- **Name** — displayed in autocomplete results and on the event
- **Type** — check "Other" for flexible options with no fixed address (e.g. Airbnb, personal arrangement)
- **Lodging** — check "This location offers lodging" to make it available in the event lodging autocomplete. Optionally add a **Booking Website** URL.
- **Image** — optional thumbnail from the WordPress Media Library; shown in the Locations list and on the event edit screen wherever the location appears (venue and lodging panels)
- **Address** — street, city, state, ZIP (hidden when "Other" is checked)
- **Description** — optional free-text notes or details about the location (admin-only)

### 2 — Build your vendor library (optional)

Navigate to **Events Invite Manager → Vendors** and add the service providers involved in your event (caterers, photographers, florists, etc.). Vendors are linked to food & beverage items and budget line items.

Each vendor has a **company name** (required), street address, email, phone, and optional notes.

### 3 — Set up categories (optional)

Navigate to **Events Invite Manager → Categories** to create your category taxonomy. Categories support one level of parent → child hierarchy and can be applied to any entity in the plugin — events, invitees, connection groups, locations, menu items, budget plans, vendors, and newsletters.

### 4 — Build your menu item library (optional)

Navigate to **Events Invite Manager → Food & Beverages** and add the food and beverage items you want to offer at your events. Items are global — create them once and assign them to as many events as needed.

Each item has a **label** (required), optional **description**, an optional **vendor** (from the vendor library), an optional per-person **price** (used in budget calculations), and optional **categories**.

### 5 — Build your gifts & registry (optional)

Navigate to **Events Invite Manager → Gifts & Registry** and add the gifts you'd like invitees to be able to purchase. Each gift has a name, description, price, optional website URL, and an optional image. After creating gifts globally, link them to specific events on the event's **Gifts & Registry** tab.

To show a MyRegistry registry instead of (or as well as) local gifts, open **Gifts & Registry → API Integrations**, add the registry's public URL, and assign it to the events it belongs to. See *MyRegistry Integrations* above.

### 6 — Create an event

Navigate to **Events Invite Manager → Events → Add New Event** and fill in the fields across the tabbed interface:

- **Details tab** — Event Name *(required)*, Description, Start/End Date & Time, optional Save the Date calendar span, Time Zone, Maximum Invitees, RSVP Deadline
- **Venue/Location tab** — search the location library to assign a venue
- **Invite Email tab** — From name, From email, subject line, and body template (use `{{ qr_code }}` and `{{ invite_url }}` to embed the QR image or RSVP link)
- **QR Code & RSVP tab** — select the WordPress RSVP page and Dashboard page for recipients
- **Lodging tab** — enable lodging and optionally pre-assign locations from the library
- **Food & Beverage tab** — enable food/beverage option flags; after saving, assign items from the global library
- **Gifts & Registry tab** — after saving, link gifts from the global library to this event

### 7 — Add invitees

Navigate to **Events Invite Manager → Invitees** and add each guest with their name, email address, phone number, and optional postal address.

### 8 — Create connection groups

Navigate to **Events Invite Manager → Connection Groups** and create reusable groups for people who commonly RSVP together (couples, families, households). Connection groups provide checkbox suggestions when adding invitees to an event. Drag rows on a group's edit screen to set the order members should be listed in — this carries over automatically when the group is added to an event.

### 9 — Send invites

Open the event edit screen, navigate to the **Invited Invitees** tab, add existing invitees, and optionally check connected people to include them in the same invitation group. Use **Send Invite** on an individual group row or **Send All Unsent Invites** to dispatch one email per unsent group. If you're moving between local, staging, and production environments, check the **QR Code Domain** setting above the Generate/Delete All QR Codes buttons — pin it to your production domain so QR codes generated locally still resolve correctly once the site goes live.

### 10 — Build your RSVP page

Create a WordPress page and set it as the event's **QR Code RSVP Page**. Optionally set an **RSVP Start** time and **Before RSVP Start Page** to send early visitors to a holding page, and an **After RSVP Deadline Page** to redirect first-time RSVP attempts that arrive after the deadline has passed. When an invitee scans their QR code the plugin redirects them to the RSVP page with `?eim_confirmation={code}` appended once RSVPs are open. The RSVP flow is driven by the `next_action` field returned by the API:

1. Call `GET /wp-json/eim/v1/rsvp?confirmation_code={code}` to get the current state.
2. Present the appropriate step based on `next_action` (`rsvp_form`, `menu_required`, `lodging_required`, `dashboard_redirect`).
3. Submit via `POST /wp-json/eim/v1/register` with per-member RSVP statuses, food/beverage selections, dietary notes, and lodging choice.
4. Repeat until `next_action` is `dashboard_redirect`, then redirect to the dashboard page.

### 11 — Build your dashboard page (optional)

Create a WordPress page and set it as the event's **Dashboard Page**. After completing the RSVP flow, invitees land here. Call `GET /wp-json/eim/v1/dashboard?confirmation_code={code}` to load all upcoming events for the group, along with RSVP summaries, published newsletters, and registry data.

### 12 — Write newsletters (optional)

Navigate to **Events Invite Manager → Newsletters** to create newsletter posts for email blasts or website display. Associate each newsletter with one or more events, assign categories and tags, and use the TinyMCE editor to write HTML content. Click **Preview Content** to see a live side-by-side preview of the rendered HTML that updates automatically as you type.

### 13 — Track your budget (optional)

Optionally build a reusable item library first at **Events Invite Manager → Budget Line Items** — the same "create once, use everywhere" pattern as the vendor and menu item libraries. Then navigate to **Events Invite Manager → Budget** to create a budget plan. Add line items with vendor, quantity, unit cost, and optional total overrides. Plans can span multiple events and the totals row shows estimated, paid, and remaining amounts at a glance.

### 14 — Add a calendar link widget (optional)

Place `[eim_calendar_links]` in the content of your RSVP page, dashboard page, or any other page that receives the `?eim_confirmation` URL parameter. The shortcode automatically resolves the event from the confirmation code and renders "Add to Calendar" buttons for Google Calendar, Apple iCal, and Outlook. It defaults to the event's timed start/end calendar entry; use `mode="save_the_date"` for the all-day span configured on the event Details tab, or `mode="both"` to render both groups.

| Attribute | Default | Description |
|-----------|---------|-------------|
| `styled` | `true` | Set to `false` to suppress the bundled stylesheet (CSS class names are still emitted for custom styling) |
| `includes` | `google,ical,outlook` | Comma-separated list of calendar types — e.g. `includes="google,ical"` to show only those two |
| `mode` | `event` | Calendar data to render: `event`, `save_the_date`, or `both` |

### 15 — Link child events (optional)

If you have events tied to a main event — a rehearsal dinner and reception around a wedding ceremony, for example — open the parent event and go to its **Child Events** tab. Link any existing, eligible event (no invitees of its own yet) as a child; everyone already invited to the parent becomes eligible to RSVP for it too, with a fully independent RSVP status per event. Children reuse the parent's QR code and confirmation code, so no separate invite email is needed — the frontend RSVP form just calls the same endpoints again with the child's `event_id`. Child guest lists are managed only from the parent; use **Unlink** or **Resync Guest List to Children** on the same tab if you need to detach a child or repair an inconsistency.

---

## Email Template Tags

Template tags are replaced with live values at send time. Tags are case-insensitive and tolerate spaces around the variable name (e.g. `{{ event_name }}` and `{{event_name}}` are equivalent).

### Invite email body

| Tag | Replaced with |
|-----|---------------|
| `{{ event_name }}` | The event's name |
| `{{ first_name }}` | Invitee's first name |
| `{{ last_name }}`  | Invitee's last name |
| `{{ full_name }}`  | First and last name combined |
| `{{ email }}`      | Invitee's email address |
| `{{ qr_code }}`       | An `<img>` tag containing the invitation group's unique PNG QR code, displayed at 480 × 480 px |
| `{{ invite_url }}`    | The same personalized RSVP URL encoded in the invitation group's QR code |
| `{{ group_names }}`   | Comma-separated names of every invitee in the invitation group, in their configured display order (see **Invitation Group Member Ordering**) |
| `{{ invitee_names }}` | Alias of `{{ group_names }}` |
| `{{ invitee_count }}` | Number of people in the invitation group |
| `{{ non_primary_names }}` | The group's other invitees, with the primary invitee (the recipient) referred to as "You" — e.g. "You, Jamie and Alex" |

### From Email field

| Tag | Replaced with |
|-----|---------------|
| `{{ current_domain }}` | The site's domain at send time (e.g. `example.com`) — useful for `noreply@{{current_domain}}` |

---

## REST API Reference

All endpoints are under the `eim/v1` namespace. All are publicly accessible — they are gated by the 16-character confirmation code embedded in the QR code URL rather than WordPress authentication.

### `GET /wp-json/eim/v1/rsvp`

Returns the current RSVP flow state for a confirmation code: event details, food/beverage options, lodging options, all group members, and a `next_action` field indicating what the frontend should present next. The event payload includes `rsvp_start_datetime`, `rsvp_start_pending`, `rsvp_before_start_url`, `rsvp_deadline`, `rsvp_deadline_passed`, `rsvp_after_deadline_url`, and `can_rsvp`. Each lodging option in the `lodging` array includes a `notes` field for event-specific context.

The response also includes a `child_events` array — a lightweight summary (`event_id`, `name`, `date`) of any events linked as children of this one, empty when there are none or when this event is itself a child. Pass an optional `event_id` query parameter matching one of those child event IDs to load the **full** flow state for that child instead, reusing the same confirmation code and identical response shape — no separate QR code or code lookup is needed per child. When resolving a child event this way, its `rsvp_before_start_url`, `rsvp_after_deadline_url`, and `dashboard_url` each carry an `&event_id=` query parameter too, so reloading one of those generated links resolves back to that specific child rather than defaulting to the parent.

**`next_action` values**

| Value | Meaning |
|-------|---------|
| `rsvp_form` | The invitee hasn't RSVP'd yet — show the RSVP form |
| `menu_required` | RSVP complete; attending members still need food/beverage selections |
| `lodging_required` | RSVP and menu complete; group still needs to choose lodging |
| `dashboard_redirect` | All steps complete — redirect to the dashboard |
| `declined` | All members declined |

### `POST /wp-json/eim/v1/register`

Validates the confirmation code and updates RSVP status for the invitation group. With a `members` array, each listed member can be updated individually. Members omitted from the payload when pending are auto-declined. Accepts group-level and member-level lodging selections, shared RSVP notes, and lodging booking notes.

Pass an optional `event_id` to submit the RSVP for a linked **child** event instead of the confirmation code's own event — the target must be a direct child of that event, and the request is rejected otherwise. Omit it (or pass the code's own event ID) for the parent, exactly as before.

**Key fields**

| Field | Type | Description |
|-------|------|-------------|
| `confirmation_code` | string | 16-character code |
| `event_id` | integer | Optional — targets a linked child event of the code's own event; omitted defaults to the code's own event |
| `members` | array | Per-member objects: `invitee_id`, `rsvp_status`, `food_option_id`, `beverage_option_id`, `dietary_notes`, `is_vegetarian`, `is_gluten_free`, `lodging_id`, `lodging_is_other`, `lodging_undisclosed` |
| `rsvp_notes` | string | Shared group notes |
| `lodging_id` | integer | Group-level lodging assignment |
| `lodging_is_other` | boolean | Group chose "Other" for lodging |
| `lodging_undisclosed` | boolean | Group prefers not to disclose |
| `lodging_booked` | boolean | Group has booked their lodging |
| `lodging_notes` | string | Free-text lodging notes |

### `GET /wp-json/eim/v1/dashboard`

Returns all upcoming events the invitation group is registered for (at least one member attending), along with RSVP details, published newsletters, and registry data per event. Requires the RSVP flow to be fully complete.

### `GET /wp-json/eim/v1/newsletters`

Returns published newsletters for all complete, upcoming events accessible from the confirmation code. Pass `newsletter_id` to fetch a single newsletter's full content. Requires the RSVP flow to be fully complete.

### `GET /wp-json/eim/v1/registry`

Returns registry gifts for all complete, upcoming events accessible from the confirmation code. Pass `event_id` to filter to one event. Includes purchase status and whether the current group has claimed each gift.

Each event's `registry`, and the combined top-level `registry`, contain:

- `gifts`: local gifts, as before. Empty when an event with a MyRegistry integration isn't set to show local gifts.
- `include_local`: whether local gifts are shown.
- `external_gifts`: imported MyRegistry gifts guests can still buy. Fields: `key` (`myregistry:{registryId}:{giftId}`), `registry_id`, `gift_id`, `position`, `title`, `description`, `image_url`, `retailer`, `price_minor`, `currency`, `formatted_price`, `formatted_regular_price`, `desired`, `received`, `remaining`, `is_partially_purchased`, `purchase_url`, `categories`, `event_ids`.
- `sources`: each source's `state` (`fresh`, `stale` or `unavailable`), `last_synced_at`, `age_seconds` and product counts.

Reading only uses stored snapshots: it never contacts MyRegistry, and guests can't choose a registry or start a sync. Guest responses under `/eim/v1/` are sent with `Cache-Control: no-store, private`. A refusal of `/registry` keeps the usual body: `{success: false, message}`, with `next_action` and `bundle` when the RSVP isn't complete.

### `POST /wp-json/eim/v1/registry/purchase`

Marks or unmarks a gift as purchased for a specific event. A group can only unmark a gift it previously marked. Returns the updated gift object.

**Fields:** `confirmation_code`, `event_id`, `gift_id`, `is_purchased` (boolean, defaults to `true`).

`/dashboard`, `/newsletters` and `/registry` (including purchase) require the whole invitation — parent and children — to be complete; a 403 includes `next_action` and a `bundle` summary. `dietary_notes` sent to `POST /register` is limited to 500 characters (the column size).

### `GET` and `POST /wp-json/eim/v1/request-guest`, `POST /wp-json/eim/v1/request-guest/cancel`

Every reply, including refusals, carries the current state:

- `enabled`: the invitation's switch. `can_request` and `blocked_reason`: `disabled`, `not_open`, `closed`, `pending` (one request at a time), `incomplete` (someone on the invitation hasn't answered), or null.
- `requests`: `request_id`, `full_name`, `status` (`pending`, `approved`, `denied`), `events` (names they'd attend) and `can_cancel`. Cancelled requests, and approved guests since taken off the invitation, aren't listed.
- `form`: a `/rsvp-bundle` body for the new guest alone, with a placeholder `invitee_id`; null when no request can be sent. `photos`: whether a photo can be sent. `rsvp_deadline`, `limits` (longest value of each field).

**Fields (request):** `confirmation_code`, `first_name`, `last_name`, and `events`, `arrivals`, `stays` as in `POST /rsvp-bundle`, using the form's `invitee_id`. Every event needs an answer and at least one must be `attending`. Optional: `email`, `notes`, `phone` (at least 7 digits, 40 characters), `street_address` (255), `city` (100), `state` (50), `zip_code` (20) and `photo`, a JPEG, PNG or WebP as a `data:image/…;base64,…` URL (3 MB, 16 megapixels).

**Fields (cancel):** `confirmation_code`, `request_id`.

Answers 201 with `request_id`; 409 when a request is already waiting (or can no longer be cancelled); 422 for the other reasons and for validation, with keys such as `guest.first_name`, `guest.phone`, `guest.photo`, `events.4` and `arrivals.2147483647`. Writes are limited to 20 per hour per code.

### `GET /wp-json/eim/v1/messages`

Returns the invitation's conversation (invitee messages and admin replies, oldest first), with `event_id` (the parent), `invitation_group_id`, `connection_group_id` (null for an individual invitation) and `max_length`. `event_id` is optional; when given it must be the code's own event or one of its children (anything else is 403).

**Fields:** `confirmation_code`, `event_id` (optional).

### `POST /wp-json/eim/v1/messages`

Sends a new invitee message to the invitation's thread (throttled to 20 per hour per code; capped at 5,000 characters). Returns `message_id` and the stored `item`.

**Fields:** `confirmation_code`, `message`, `event_id` (optional).

### `GET /wp-json/eim/v1/rsvp-bundle` and `POST /wp-json/eim/v1/rsvp-bundle`

See **Combined RSVP** above. POST body:

```json
{
  "confirmation_code": "…",
  "expected_revision": "…",
  "events": [{
    "event_id": 4,
    "members": [{ "invitee_id": 17, "rsvp_status": "attending", "food_option_id": 5, "beverage_option_id": 9, "dietary_notes": "…", "is_vegetarian": true, "is_gluten_free": false }],
    "lodging_id": 3, "lodging_booked": true, "lodging_notes": ""
  }],
  "arrivals": [{ "invitee_id": 17, "status": "datetime", "date": "2027-06-11", "time": "15:30" }],
  "stays": [{ "invitee_id": 17, "choice": "lodging:3" }, { "invitee_id": 18, "choice": "other", "details": "Cabin" }],
  "rsvp_notes": "…"
}
```

Required for every guest attending something after the save (unless already stored): an arrival (`unknown`, `date` or `datetime` — `unanswered` is refused) and a stay when lodging is offered. `dietary_notes`, `is_vegetarian` and `is_gluten_free` are optional: blank means none, and one that isn't sent keeps its stored value. The per-event `lodging_*` fields are still accepted.

Text guests type (dietary notes, stay and lodging details, the RSVP note, messages) is plain text, stored as typed, including `<`, by `Services\GuestText::clean()`: only line breaks, control characters and the ends are tidied. Escape it wherever it's shown. The theme's `RsvpMapper.storedText()` mirrors that method to confirm saves.

An event everyone declined still reports `requires_food`, `requires_beverage` and `requires_lodging`, and the invitation's `stay` options are still returned, so a guest can attend other events or change their mind. Declined events never count as missing answers.

Arrival `status` is `unanswered` (clears it), `unknown`, `date` or `datetime`. Validation errors come back as 422 with dotted keys such as `events.4.members.17.food_option_id`, `events.4.lodging` and `arrivals.17.arrival_date`.

### Guest content visibility

Newsletters and the registry are shown to invitations whose whole invitation is complete **and** that have someone attending the event. A site can show them to every completed invitation, including ones that declined everything:

```php
add_filter('eim_guest_content_requires_attendance', '__return_false');
```

Authorisation and publication checks apply either way.

---

## Database Tables

| Table | Description |
|-------|-------------|
| `{prefix}eim_events` | Event records including venue FK, RSVP page ID, before-start page ID, after-deadline page ID, dashboard page ID, date/time, food/beverage flags, RSVP start/deadline, invite email template, and an optional `parent_event_id` FK + `child_sort_order` for the parent/child event relationship |
| `{prefix}eim_invitees` | Global invitee profile records |
| `{prefix}eim_event_invitees` | Event membership assignments for individual invitees |
| `{prefix}eim_locations` | Global location catalogue — venues and lodging options shared across all events; includes an optional `booking_url`, `description` (admin notes), and `image_attachment_id` for a WordPress Media Library thumbnail |
| `{prefix}eim_event_lodging` | Pivot table linking events to their lodging location options; includes a `notes` column for event-specific notes unique to each event/location pairing |
| `{prefix}eim_qr_codes` | QR code records: confirmation code, event/group FKs, and uploads-relative SVG path with companion PNG beside it |
| `{prefix}eim_invitee_connection_groups` | Reusable global relationship groups (couples, families, households, custom) |
| `{prefix}eim_invitee_connection_group_members` | Pivot table linking global invitees to reusable connection groups; includes a `sort_order` column controlling display order, drag-and-drop reorderable on the group's edit screen |
| `{prefix}eim_event_invitation_groups` | Event-specific invitation groups; each group has one primary invitee and one email/QR code. An optional `inherited_from_group_id` FK marks a group as materialized from a parent event's group for a linked child event |
| `{prefix}eim_event_invitation_group_members` | Per-person RSVP status, registration timestamp, food/beverage/lodging selections, dietary restrictions (`is_vegetarian`, `is_gluten_free`) and notes, seat assignment, and a `sort_order` column controlling display order (defaults from the connection group's order, independently adjustable per event) |
| `{prefix}eim_menu_items` | Global food and beverage menu item library — label, description, price, vendor FK |
| `{prefix}eim_event_menu_items` | Pivot table linking events to their assigned menu items from the global library |
| `{prefix}eim_vendors` | Global vendor library — company name, contact details, and free-text notes |
| `{prefix}eim_budget_plans` | Budget plan records with name, description, target amount, and currency |
| `{prefix}eim_budget_plan_events` | Pivot table linking budget plans to one or more events |
| `{prefix}eim_budget_items` | Global budget item library — label, vendor FK, unit cost, and notes |
| `{prefix}eim_budget_line_items` | Budget line items linking a global item to a plan, with quantity, paid amount, and notes |
| `{prefix}eim_gifts` | Global gift library — name, description, price, website URL, and image attachment |
| `{prefix}eim_gift_events` | Pivot table linking gifts to events |
| `{prefix}eim_gift_purchases` | Purchase status per gift+event: is_purchased, purchased_at, purchased_by_group_id |
| `{prefix}eim_event_messages` | Invitee/admin message threads, per event and invitation group (`invitation_group_id`, v48); `connection_group_id` is 0 for individual invitations |
| `{prefix}eim_rsvp_arrivals` | Anticipated first arrival per person per parent invitation group (v48) |
| `{prefix}eim_rsvp_stays` | Where each person will stay, per parent invitation group (v49) |
| `{prefix}eim_requested_invitee_add_ons` | Pending guest requests submitted by invitees via the REST API, awaiting admin approval |
| `{prefix}eim_newsletters` | Newsletter post records with title, HTML content, status, and publish date |
| `{prefix}eim_newsletter_events` | Pivot table linking newsletters to one or more events |
| `{prefix}eim_newsletter_tags` | Managed newsletter tag list (name, slug) |
| `{prefix}eim_newsletter_tag_map` | Pivot table linking newsletters to their tags |
| `{prefix}eim_categories` | Unified category taxonomy — name, slug, optional parent ID for one-level hierarchy |
| `{prefix}eim_category_map` | Pivot table linking categories to any entity type (event, invitee, vendor, menu_item, etc.) |
| `{prefix}eim_attachment_map` | Files attached to budget items and event notes: `entity_type` / `entity_id` → Media Library attachment, with display order (v50) |

---

## Developer Notes

- **PHP 8.1+ features in use:** readonly constructor properties, named arguments, `match` expressions, `str_contains`, `str_starts_with`.
- **JavaScript:** ES2022 classes with private fields (`#field`), async/await, dynamic `import()`. Separate IIFE scripts handle each admin page: `admin-events.js` (events list search/sort/pagination), `admin-invitees.js` (invitee table, event invitee picker, connection group list/member picker and drag-and-drop reordering, event groups search/sort, seat assignment AJAX saves and the flat seating table, invitation group member order editing, menu item pickers), `admin-locations.js` (locations table search/sort), `admin-menu-items.js` (food and beverage tables search/sort/pagination), `admin-budget.js` (budget plans and line items), `admin-newsletters.js` (newsletter list search/sort), `admin-categories.js` (category picker widget and category list). The location autocomplete system is split into ES modules under `assets/js/modules/`. Tab switching on the event edit screen and the newsletter content preview are implemented as inline IIFE scripts. No build tool or transpilation step is required.
- **No build tool required:** JS is authored in native ES2022 and loaded directly — no bundler or transpilation step.
- **Autoloading:** PSR-4 via Composer. All classes live under the `EventsInviteManager\` namespace in `src/`.
- **QR code storage:** SVG and PNG files are written to `{wp-uploads}/eim-qr-codes/event_{event_id}_group_{group_id}/` via `wp_upload_dir()` — not inside the plugin directory — so they survive plugin updates. Files are deleted from disk whenever the associated DB record is removed.
- **Referential integrity:** No database-level foreign keys are used. Deletion cascades are handled in PHP: deleting an event removes its invitee assignments, lodging assignments, menu item assignments, invitation groups, invitation group members, messages, requested add-ons, gift links, and QR codes; deleting a location nulls `events.venue_id` and removes its lodging pivot rows; deleting a menu item removes its event pivot rows; deleting a vendor nulls `menu_items.vendor_id` and `budget_line_items.vendor_id`; deleting an invitee removes them from connection groups and invitation groups; deleting a gift removes its event links and purchase records; deleting any entity removes its `eim_category_map` rows; deleting a budget item or event note removes its `eim_attachment_map` rows (never the Media Library files), and deleting a Media Library file removes the rows that point at it. `Event::delete()` itself (not just the admin caller) refuses to delete an event that still has linked child events, so no code path can leave a child pointing at a nonexistent parent.
- **Category system:** `Category::forEntities(string $entityType, array $entityIds)` bulk-loads categories for an entire list in one JOIN query (keyed by entity ID), avoiding N+1 lookups in list-table renders. `Category::forEntity()` loads for a single entity. `Category::syncToEntity()` atomically replaces all category assignments for an entity.
- **`eim_change` hook:** `EimChangeEvent::dispatch(string $type, string $changeType, mixed $data)` fires `do_action('eim_change', $event)` after every successful create, update, or delete. The `EimChangeEvent` value object (in `EventsInviteManager\Hooks\EimChangeEvent`) carries `TYPE_*` and `ADDED`/`EDITED`/`DELETED` constants. For deletes, the data snapshot is captured before the record is removed.
- **REST API architecture:** `RestController` is a slim router. Each feature area has its own controller class (`RsvpController`, `DashboardController`, `NewsletterController`, `RegistryController`, `GuestRequestController`, `MessagesController`) extending `AbstractApiController`, which holds all shared payload-building helpers.
- **Parent/child event architecture:** `ChildEventInvitationSync` (`EventsInviteManager\Services`) is the transactional orchestrator for keeping a child event's materialized invitation groups in sync with its parent — it wraps a parent-side mutation and all of its child-side effects in one transaction whenever the event actually has children, and exposes the explicit `linkChildEvent()` / `unlinkChildEvent()` / `reconcile()` operations used by the admin's Child Events tab. Every write inside `InvitationGroup`'s inheritance-propagation methods (`createInheritedFrom()`, `reconcileInheritedGroup()`, and the private `*ToInheritedChildren()`/`deleteInheritedChildGroups()` helpers) checks its own result and returns/bubbles up failure rather than continuing silently, so a mid-cascade database error rolls back the whole mutation instead of committing a parent and its children out of sync. `reconcileInheritedGroup()` is a genuine diff against the parent's current membership (add missing members, remove stale-but-untouched ones, fix a mismatched primary or sort order) — not just a re-run of the initial creation step, so "Resync Guest List to Children" can actually repair an existing child group, not only create a missing one. `RelatedEventAccessResolver` centralizes the REST layer's cross-event authorization: given a confirmation code and an optional target `event_id`, it verifies the QR's own group actually belongs to the QR's own event, then verifies the target is a direct child of that event, before handing back the resolved `Event`/`InvitationGroup` pair — it never authorizes access based on a shared invitee alone, and it never creates data (that only happens through a live mutation or the explicit reconcile action).
- **Tests:** `tests/run.php` runs integration tests through the real REST server against a **separate** database (it refuses any name without "test"): copy the site database (`mysqldump local | mysql local_eim_test`), then `EIM_TEST_DB=local_eim_test EIM_TEST_DB_HOST=localhost:/path/to/mysqld.sock [EIM_SOURCE_DB=local] php tests/run.php`. Fixtures are tagged `[EIM TEST]` and removed afterwards; with `EIM_SOURCE_DB` the migration test checks every pre-existing response row is unchanged.
- **Server-rendered template integration:** `RsvpFlowResolver::resolveConfirmationCodeToArray(string $confirmationCode): array|false` resolves a confirmation code straight to a flat, snake_case-keyed array — event, group, per-member RSVP/menu/lodging state (including each member's `sort_order`), and QR code URLs — without going through the REST API. Intended for WordPress theme page templates that need RSVP state server-side (e.g. rendering a custom RSVP page in PHP rather than via `fetch()`), sparing them an extra HTTP round-trip. Returns `false` when the code doesn't resolve.

---

## Author

**Chris Paschall** — built for the Chris & Jamie Wedding  
License: GPL-2.0-or-later
