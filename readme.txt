=== MM Register ===
Contributors: mariuszmirecki
Requires at least: 6.0
Tested up to: 6.5
Requires PHP: 8.1
Stable tag: 2.18.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Private back-office register for NET ENGLISH: weekly lesson calendar,
students / classes / companies database, a computed monthly settlement
report and a register of issued documents with paid/unpaid tracking.

== Description ==

MM Register recreates the REGISTER Google Sheet's scheduling core inside
WordPress: a Monday–Friday weekly calendar grid where filling a slot with a
class name books a billable lesson, and a monthly settlement report — computed
entirely from booked lessons and their fee snapshots — that says exactly what
to bill each student, including TBT monthly surcharges and group splits.

The Events page is the other half: a chronological register of the documents
actually issued — invoice, revolut or cash — with KSEF, SENT and PAID ticks,
a payment date and a running total of everything still outstanding. Amounts
are taken from the computed settlement with one click and then frozen, so no
figure is ever retyped and later lesson edits never rewrite an issued
document.

This is a single-user administrator tool. It produces no front-end output and
loads its assets only on its own admin pages. It does not issue invoices
(handled externally by the KSeF program) — it produces the per-student "to
bill" numbers, with copy and CSV export, and records what was issued against
them.

Pure PHP + vanilla JavaScript. No jQuery, no external frameworks.

== Installation ==

1. Upload the `mm-register` folder to `/wp-content/plugins/`.
2. Activate the plugin through the Plugins menu. Database tables are created
   (and any pending upgrade runs) on activation.
3. Go to Register → Tools → Import to load data from a JSON file (dry-run
   first). See docs/import-format.md.

== Changelog ==

= 2.18.0 =
* Payment e-mails: the three lists (payment requests, reminders, thank-yous)
  and the settings are folded sections at the top, each showing its counts
  ("12 to send · 2 nobody to e-mail · 1 skipped"); open one to work in it.
  The section you just used stays open after sending or skipping.
* Skip: any e-mail — including invoices with nobody to e-mail — can be
  removed from its list without sending (e.g. you contacted them another
  way). Skipped ones are listed under "skipped" with Restore. A skipped
  reminder comes back after "remind every" days if the invoice is still
  unpaid; skipped requests and thank-yous stay skipped. No DB change
  (logged in mmr_event_emails with ok = 2).

= 2.17.1 =
* Payment e-mails: when a class's members pay separately, each member's own
  invoice goes to that member's e-mail — not the class payment contact, and
  no longer skipped as "a group without a contact".

= 2.17.0 =
* Settlement "To bill" is now what is left: lines with no issued event yet
  (a draft still counts as to bill). It falls to 0 zł — and turns green —
  once everything is issued; the tooltip keeps the month's full figure.
* Settlement filter: "Show not settled" — only classes with a line still
  lacking an issued event (and, in a split class, only those sub-rows).
* Rozliczenie event panel: a Prepaid credit table per line — balance before
  the month, top-ups in it, lessons this month (count and amount) and the
  balance after — above Confirm rozliczenie.
* Events: the Type column is wide enough for "Rozliczenie".
* No database change.

= 2.16.0 =
* Two companies per class, 50/50: a class can have a "Second company — pays
  half". Settlement then shows one line per company (half the class's
  to-bill each; an odd grosz goes to the first company) and drafts one
  invoice event per company — "AWP32PH, Company X". Not for classes billed
  per member or rozliczenie classes. An event made for the whole class
  before the split still counts as covering both halves.
* Class form: both company fields are type-to-search.
* DB 2.11: classes.company2_id (NULL for every existing class).

= 2.15.0 =
* Fix: a member's own event (Members pay separately) now gets the member's
  own settle method as its type. It used to be re-derived from the class on
  save (E4P3: an invoice member's event came out as Revolut). The Events form
  shows the same type for such an event.
* Settlement event panel: every event has an "Open draft" / "Open in Events"
  button, whatever its type, so notes can be added before issuing. "Mark as
  requested" is gone — a Revolut draft is issued by ticking Sent in Events.
* Class form: the members' Own settle and Own company fields are
  type-to-search (start of a name, Polish letters folded), like the student
  picker, instead of browser datalists.
* No database change.

= 2.14.0 =
* Members pay separately, each their own way: in a class's Members list a
  member can now have an Own settle method and an Own company (empty = as
  the class). Settlement then drafts that member's event with their method —
  e.g. one member by Revolut, another by invoice to her company — and the
  member row shows the method / company that differ from the class. Not
  applied to rozliczenie (prepaid credit) classes.
* DB 2.10: class_members gets settle_method and company_id (NULL for every
  existing row, so nothing bills differently until you set them).

= 2.13.0 =
* Payment requests: a third e-mail, "New payment requests" at the top of
  Events → Payment e-mails — issued, unpaid invoices from the last 60 days
  whose request has not been sent (all ticked). Same look as the reminder:
  invoice table with the lessons' month, "How to pay" box, and a pay-by date
  ({due_date} = issue date + "remind after" days). Sent once per invoice.
* New placeholders {due_date} and {month}; the invoice table names the month
  the lessons were in when the invoice came from Settlement.
* The class payment contact is always used when filled in (e.g. a child's
  parent on a one-to-one class) — the form now says so. No DB change.

= 2.12.0 =
* Events → Payment e-mails: reminders for unpaid invoices and thank-you
  e-mails for payments, in The Blue Tree style (logo header, invoice table,
  "How to pay" box), with an HTML and a plain-text part.
* Reminders list unpaid invoices older than "remind after" days; rows not
  reminded within "remind every" days start ticked. Several invoices for the
  same person go in one e-mail; partial payments show what is still due.
  Nothing is sent without pressing Send.
* Thank-yous: sent from the bank statement's Apply (box ticked by default),
  or from the list of recent payments not thanked yet. Never sent twice.
* Classes get a payment contact (name + e-mail) — who receives payment
  e-mails for a group or company class. A one-to-one class uses the
  student's own e-mail.
* Editable texts with placeholders, live previews and "send a test to me".
  The Events list shows "Reminded 2× · last 20 Nov" / "Thanked …".
* DB version 2.9 adds mmr_classes.contact_name / contact_email and the
  mmr_event_emails log table. Export version 9 (classes[].contact_*).

= 2.11.0 =
* Events → Match bank statement: upload the bank's CSV export (mBank or
  Revolut) and every incoming
  payment is matched to the unpaid events it settles — by invoice number
  (eFA numbers and KSeF reference numbers, several per transfer), then by
  payer name and amount, including bulk payments without numbers. Rows are
  Matched (ticked), Suggested or Check; nothing is written until Apply.
* Applying marks events paid on the bank date and notes bulk payments. A
  payment smaller than the invoice adds a "partial payment" note and leaves
  the event unpaid; the next payment for the rest completes it.
* Transfers from your own accounts are ignored ("Always ignore account", or
  "Always ignore <payer>" for Revolut, whose export has no sender account).
* Revolut CSV tested with a real export; its double-encoded Polish letters
  are repaired.
  Lines already processed are remembered, so overlapping statements are safe.
* DB version 2.8 adds the mmr_bank_lines table only.

= 2.10.0 =
* Prepaid payments become events: a rozliczenie class gets "Prepayments are
  paid by" (Invoice / Revolut / Cash) in its Prepaid credit box, and every new
  payment (class form or Settlement top-up) creates a draft event of that type,
  issued by hand in Events. Existing payments offer Create draft. A draft
  follows its payment; an issued event locks the payment's date, amount and
  payer. Monthly rozliczenie events and balances are unchanged.
* Payments keep their IDs across class saves.
* DB version 2.7 adds mmr_classes.prepay_method only.
* Export version 8 (classes[].prepay_method, credit event source); version 7
  files still import.

= 2.9.0 =
* Per-member prepaid credit: in a rozliczenie class with "Members pay
  separately" and at least two members, each payment belongs to one member
  (Paid by) and each member has their own balance from their share of the
  lessons they were in. Group chip on the class row, member chips on member
  lines, a members table in the credit panel and a Paid by field on top-ups.
  Payments with no member are listed as unassigned. DB version 2.6 adds
  mmr_class_credits.student_id only.
* Export version 7 (credits[].student_ref); version 6 files still import.

= 2.8.0 =
* Prepaid credit for rozliczenie classes: payments (credit + top-ups) on the
  class form, a balance chip on Settlement rows (good / running low / used up /
  overdrawn) and a credit panel with facts, ledger and a top-up form. The
  balance is computed from lesson fee snapshots, never stored. DB version 2.5
  adds mmr_class_credits only.
* Settlement: settle-method filter dropdown; the text filter now matches class
  and company only.
* Export version 6 (classes[].credits); version 5 files still import.

= 2.7.0 =
* Settlement: draft events from billable lines — an Event column with status
  chips, Create event per line, Combine into one event for ticked lines with
  the same payer and settle method, and Create drafts for remaining. An event
  panel updates, trims, issues, pays or deletes a draft. DB version 2.4 adds
  mmr_events.is_draft / lines_total and mmr_classes.pay_per_member.
* Classes: "Members pay separately" — one billable line per member.
* Events: new rozliczenie type (prepaid drawdown; no KSeF / sent / paid, never
  in the totals), Drafts filter and chip, ?edit={id} deep link. Drafts and
  rozliczenie are excluded from Issued / Received / Outstanding.
* Export version 5 (pay_per_member, is_draft, lines_total); version 4 files
  still import.

= 2.5.0 =
* New Events page and mmr_events table (DB version 2.2): the receivables
  register — a chronological list of issued documents (invoice / revolut /
  cash) with document number, issue date, payer, amount, KSEF / SENT / PAID
  ticks, payment date and notes. Year, type, status and search filters, with
  Issued / Received / Outstanding chips scoped to the visible rows.
* Events: KSEF, SENT and PAID are inline checkboxes — ticking PAID fills in
  today's payment date and updates the totals without a page reload. KSEF
  applies to invoices only, enforced server-side.
* Events: "Take from settlement" fills Who, Amount and Type from the computed
  monthly settlement — per class, per student (TBT included) or per company
  (its classes summed and named) — so no number is retyped between pages. The
  picker flags a suggestion that already produced an event for that month.
* Amounts are snapshots: editing lessons in an already-billed month never
  changes an existing event.
* Import/export payload version 3 → 4, adding an "events" section. Older v3
  exports still import unchanged.

= 2.4.0 =
* Settlement: added a filter box above the per-class table. Typing narrows the
  table by class name, company or settle method; the table's own total follows
  the filter while the Month total and To bill chips stay full-month.
* Settlement: added a Lessons pill showing the month's lesson count, coloured
  against monthly targets the same way the calendar's weekly pill is. Tune the
  bands with the mm_register_month_lesson_thresholds filter.
* Month names are now English everywhere ("July 2026", not "lipiec 2026"),
  matching the English weekday abbreviations, and the month shown on the
  Settlement page is larger.

= 2.3.0 =
* Settlement: the Class, Company and Settle method headers on the per-class
  table are now sortable. Click to sort ascending, click again to reverse.
  Blank companies always sort last, the chosen sort persists across month
  navigation, and expanded member breakdowns stay open and attached to their
  own class through a sort.

= 2.2.0 =
* Calendar: larger type scale, English weekday abbreviations and bold dates.

= 2.1.0 =
* Students: added phone, second e-mail and level (CEFR) fields; the list now
  shows Name / Level / Phone / Email / Status.
* New Companies page and table (invoice/billing details) with full CRUD,
  archive-not-delete and duplicate-name protection.
* Classes: replaced the Sort name field with a searchable Company link and
  removed the Venue field. The upgrade backs up the classes table to
  wp-content/uploads/mm-register-backups/ before dropping those columns.
* Settlement: added a Company column to the per-class and per-student tables
  and the CSV export.

= 2.0.0 =
* Trim: removed Receivables, Budget, Expenses and Projections (pages,
  handlers, tables). The upgrade backs the dropped tables up to
  wp-content/uploads/mm-register-backups/ first.
* Students and Classes split into standalone pages with search, filters and
  archive/restore.
* Settlement reworked into a read-only computed monthly report with a
  per-student "to bill" summary, copy-to-clipboard and CSV export.
* Calendar now fills the full admin content width; modal forms rebuilt on a
  grid so no field can overflow the modal.

= 1.0.0 =
* Initial build to specification: Calendar, Settlement, Receivables,
  Students & Classes, Budget, Expenses, Projections, Tools (import/export/wipe).
