# MM Register — Import JSON format

The MM Register importer (Tools → Import) accepts a single JSON file. This
document defines that format. The JSON is produced **separately** from
`REGISTER_2026.xlsx` (a converter step keeps PhpSpreadsheet out of the plugin).

The importer is:

- **Dry-run first** — shows counts and warnings without writing anything.
- **Guarded** — refuses to run on non-empty tables unless *merge* is enabled.

---

## Top-level shape

```json
{
  "version": 9,
  "companies": [],
  "students": [],
  "classes": [],
  "lessons": [],
  "events": []
}
```

Every top-level key is optional; a missing array is treated as empty. Order in
the file does not matter — the importer resolves cross-references itself.
Only companies, students, classes (with members), lessons and events are
imported; any other top-level keys are ignored.

`events` arrived with **version 4** (plugin 2.5.0). A version 3 file, which has
no `events` key, still imports exactly as before.

**Version 5** (plugin 2.7.0) adds `classes[].pay_per_member` and
`events[].is_draft` / `events[].lines_total`, plus the `rozliczenie` event
type. A version 4 file imports unchanged: the missing fields default to
`pay_per_member = 0`, `is_draft = 0` and `lines_total = null`.

**Version 6** (plugin 2.8.0) adds `classes[].credits`, the prepaid-credit
payments of a rozliczenie class. A version 5 (or older) file has no `credits`
key and imports unchanged: no payments are created.

**Version 7** (plugin 2.9.0) adds `classes[].credits[].student_ref`, who paid
a payment. A version 6 file has no `student_ref` and imports unchanged: its
payments are stored unassigned.

**Version 8** (plugin 2.10.0) adds `classes[].prepay_method` and the `credit`
event source (a prepaid payment's event). A version 7 file imports unchanged:
`prepay_method` is stored as null (= invoice).

**Version 9** (plugin 2.12.0) adds `classes[].contact_name` /
`classes[].contact_email`, who receives payment e-mails for the class. A
version 8 file imports unchanged: no contact is set.

## References (`ref`)

Because real database IDs are unknown before import, entities are linked by
**string references** you assign, not by numeric IDs:

- A `company` may carry a `ref` (e.g. `"co_awp"`).
- A `student` may carry a `ref` (any unique string, e.g. `"s_jakub"`).
- A `class` may carry a `ref` (e.g. `"c_psych12"`).
- Class members link to a student via `student_ref`.
- A class links to a company via `company_ref`.
- Lessons link to a class via `class_ref`.

As a fallback, if a `ref` is omitted, the entity **name** is used as its
reference (this applies to companies and classes too — a class may name its
company via `company_ref` or the company's exact `name`, and a lesson may name
its class via `class_ref` or `class_name`). Unknown references produce a
**warning**; unknown class refs on lessons cause those lessons to be **skipped**
(not fatal).

---

## `companies`

| field | type | notes |
|---|---|---|
| `ref` | string | optional; unique reference for linking |
| `name` | string | **required**, unique (case-insensitive) |
| `address` | string | multi-line, as it should appear on an invoice |
| `nip` | string | Polish tax ID, digits and separators as typed |
| `notes` | string | PO numbers, invoice-portal quirks, contact person, etc. |
| `status` | `"active"` \| `"archived"` | optional, default `active` |

```json
{ "ref": "co_awp", "name": "AWP UW", "nip": "525-000-00-00", "address": "ul. …\n00-000 Warszawa" }
```

## `students`

| field | type | notes |
|---|---|---|
| `ref` | string | optional; unique reference for linking |
| `name` | string | **required** |
| `email` | string | optional |
| `email_2` | string | optional; secondary e-mail |
| `phone` | string | optional; free text (`+48`, spaces, dashes allowed) |
| `level` | string | optional; CEFR-ish free text (`A1`–`C2`, `B2+`, `Matura`…) |
| `tbt_monthly_fee` | number | optional, default 0 |
| `notes` | string | optional |
| `status` | `"active"` \| `"archived"` | optional, default `active` |

```json
{ "ref": "s_jakub", "name": "Jakub Nowak", "email": "j@x.pl", "phone": "+48 600 100 200", "level": "B2", "tbt_monthly_fee": 25 }
```

## `classes`

| field | type | notes |
|---|---|---|
| `ref` | string | optional |
| `name` | string | **required** — this is what shows in the calendar grid |
| `fee` | number | price per lesson for the whole class |
| `client_type` | string | free text (`private`, `AWP`, `PWC`, …) |
| `company_ref` | string \| null | reference (or exact name) of a company; omit/`null` for private students |
| `company2_ref` | string \| null | (2.16) a second company paying half — Settlement bills the class as two lines, 50/50; omit/`null` for one payer |
| `settle_method` | string | `invoice` / `REVOLUT` / `rozliczenie` / other |
| `pay_per_member` | 0 \| 1 | optional, default 0. *Members pay separately*: the Settlement page offers one billable line (and one draft event) per member instead of one for the class |
| `prepay_method` | `"invoice"` \| `"revolut"` \| `"cash"` \| null | optional (v8). *Prepayments are paid by* — the type of each prepaid payment's event. Absent, `null` or anything else = invoice |
| `contact_name` | string \| null | optional (v9). Payment contact — who reminders and thank-yous go to |
| `contact_email` | string \| null | optional (v9). Payment contact's e-mail; empty = the only member's own e-mail |
| `notes` | string | optional |
| `status` | `"active"` \| `"archived"` | optional |
| `members` | array | see below |
| `credits` | array | optional (v6). Prepaid-credit payments, see below; `[]` when the class has none |

Each `members` entry:

| field | type | notes |
|---|---|---|
| `student_ref` | string | reference (or student name) of a member |
| `share_per_lesson` | number \| null | member's per-lesson share; `null`/omitted = equal split of `fee` |
| `settle_method` | string \| null | (2.14) member's own settle method when the class has `pay_per_member`; `null`/omitted = as the class |
| `company_ref` | string \| null | (2.14) member's own company (a company `ref` or name); `null`/omitted = as the class |

A 1-on-1 class has exactly one member with `share_per_lesson: null`.

Each `credits` entry (a payment into a rozliczenie class's prepaid credit — the
earliest one is the credit and starts the countdown, later ones are top-ups):

| field | type | notes |
|---|---|---|
| `date` | string | **required**, `YYYY-MM-DD` |
| `student_ref` | string \| null | optional (v7). Who paid — a student `ref` (or exact name), resolved like `members[].student_ref`. Absent, `null` or unresolved = unassigned |
| `amount` | number \| string | **required**, above 0 (`3600`, `"3600.00"`, `"3 600,00"`) |
| `note` | string | optional, cut to 190 characters |

Entries are validated exactly like the class form's *Prepaid credit* rows; an
invalid entry (bad date, amount 0 or unparseable) is skipped silently.
Payments are imported whatever the class's `settle_method`: a class switched
away from rozliczenie keeps its payments hidden, so they round-trip. The
balance is never imported — it is computed from the lessons' `fee_snapshot`
(or, in per-member mode, from each member's share in `shares_snapshot`).

```json
"credits": [
  { "date": "2026-03-02", "student_ref": "s_kasia", "amount": 3600, "note": "zapłaciła z góry" },
  { "date": "2026-09-14", "student_ref": null, "amount": 1800, "note": "" }
]
```

```json
{
  "ref": "c_psych12",
  "name": "English for Psychologists 1.2",
  "fee": 200,
  "client_type": "AWP",
  "members": [
    { "student_ref": "s_kamil", "share_per_lesson": null },
    { "student_ref": "s_kasia", "share_per_lesson": null },
    { "student_ref": "s_tamara", "share_per_lesson": null },
    { "student_ref": "s_magda", "share_per_lesson": null }
  ]
}
```

## `lessons`

One entry per booked lesson. **The fee printed in the sheet becomes
`fee_snapshot`** — do not re-derive it from the current class fee.

| field | type | notes |
|---|---|---|
| `class_ref` | string | reference (or `class_name`) of the class |
| `date` | string | `YYYY-MM-DD`, Monday–Friday |
| `slot` | integer | 1–12, vertical position in the day column |
| `fee_snapshot` | number | fee for this lesson; omit to use the class fee |
| `note` | string | optional |

```json
{ "class_ref": "c_psych12", "date": "2026-06-03", "slot": 4, "fee_snapshot": 200 }
```

Member share snapshots are computed at import time from the class members and
`fee_snapshot`, so later membership changes never rewrite past months.

## `events`

One entry per document issued (Events page), with every class it bills listed
in `class_refs` — one row per event, never one row per class.

The "who" is a set of class references plus an optional free-text remainder;
`payer_label` is the readable snapshot composed from the two. An entry needs
at least one of `class_refs`, `who_text` or `payer_label`, or it is skipped
with a warning.

| field | type | notes |
|---|---|---|
| `type` | `"invoice"` \| `"revolut"` \| `"cash"` \| `"rozliczenie"` | **ignored when it can be derived** — see below; anything else becomes `invoice`. `rozliczenie` records prepaid lessons drawn down: never money owed, so `ksef`, `sent` and `paid` are forced to 0 |
| `doc_number` | string | KSeF ID, `czekam na PO`, or empty |
| `issue_date` | string | `YYYY-MM-DD`; an invalid or missing date becomes today |
| `class_refs` | string[] | class `ref`s this document bills; refs that match no class are dropped |
| `who_text` | string | the free-text remainder — a payer with no class on record |
| `payer_label` | string | the readable "who". **Written by the importer**, composed from the resolved classes and `who_text`. Supplied on its own (a pre-2.3 export) it is imported verbatim as `who_text` — an old string is never guessed back into a class |
| `amount` | number | snapshot of what was billed; never re-derived from lessons |
| `ksef` | 0 \| 1 | **forced to 0 unless `type` is `invoice`** |
| `sent` | 0 \| 1 | |
| `paid` | 0 \| 1 | |
| `paid_date` | string \| null | `YYYY-MM-DD`; defaults to today when `paid` is 1 and it is empty, and is cleared when `paid` is 0 |
| `notes` | string | optional |
| `source_kind` | `"class"` \| `"student"` \| `"company"` \| `"credit"` \| null | where the amount was taken from; anything else becomes null. `credit` (v8) = a prepaid payment's event: it keeps its `type` instead of deriving rozliczenie from its class |
| `source_id` | integer \| null | id of that class / student / company. **Always dropped for `credit`** — payment IDs of the exporting site mean nothing here, so an imported credit event is unlinked and its payment offers *Create draft* again |
| `source_period` | string \| null | `YYYY-MM` the suggestion came from |
| `is_draft` | 0 \| 1 | optional, default 0. A draft created from the Settlement page and not yet issued; left out of the Issued / Received / Outstanding totals. **Forced to 0** when `doc_number` is non-empty or `sent` / `paid` is 1 |
| `lines_total` | number \| null | optional, default null. The settlement figure a draft was created from — used only to flag drift; never copied into `amount`. `null` for manual events (no drift check) |

```json
{
  "type": "invoice",
  "doc_number": "eFA/2026/07/03/8/KSeF",
  "issue_date": "2026-07-03",
  "class_refs": [ "c_awp_a", "c_awp_b" ],
  "who_text": "",
  "payer_label": "AWP Group A, AWP Group B",
  "amount": 3612,
  "ksef": 1, "sent": 1, "paid": 0,
  "paid_date": null,
  "notes": "NIP 525-000-00-00",
  "source_kind": "company", "source_id": 3, "source_period": "2026-06"
}
```

Every field goes through the same validator the Events form uses, so an import
can never produce a row the UI would refuse — in particular a `revolut` or
`cash` event with `ksef: 1`, or a payment date on an unpaid row.

`type` is derived, not read, whenever the referenced classes agree: when every
class in `class_refs` has a `settle_method` mapping to the same event type,
that type wins over whatever the entry supplies. A supplied `type` is used only
when derivation cannot succeed — classes that settle differently, a class with
no settle method, or no `class_refs` at all.

The `source_*` trio is imported as-is. Note that `source_id` refers to a
database id, not an import `ref`: after importing into an empty install those
ids are only meaningful if the classes/students/companies kept their original
ids, so treat the trio as provenance metadata rather than a link. It only ever
drives the picker's "already billed" hint.

---

## Export

The Tools → Export button produces a JSON file in exactly this format (with
`ref` values auto-generated as `co{id}` / `s{id}` / `c{id}`), so an export can
be re-imported into an empty install and re-link correctly.

## Validation checklist

- A full import should dry-run cleanly and produce matching month totals on
  the Settlement page for every imported month.
- Because fees are snapshotted per lesson, changing a class fee afterwards must
  not alter past-month totals.
- A fresh export re-imported into an empty install reproduces the events
  exactly, and the Events page's Outstanding chip matches the source install's
  for the same year.
