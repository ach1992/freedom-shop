# Telegram presentation boundary

AChBot uses one optional presentation layer immediately before both form-encoded
and multipart Telegram Bot API requests. It is an **opt-in rendering facility**,
not a message/router, financial state, or content migration.

## Default and authority

With no presentation policy, ordinary wire payloads pass through unchanged.
Internal icon hints are always consumed before serialization. A configured
owner or catalog policy selects ordinary alternatives for managed content
when Premium is disabled. The outgoing method, recipient, callback data,
ReplyKeyboard press text, timeout and return contracts remain unchanged. The optional decoration
requires no additional runtime database fields.

The optional configuration belongs in the instance's private `baseInfo.php`,
not in catalog entries or a shared public file. The documented sample in
`baseInfo.example.php` is disabled. Never publish real bot credentials.

```php
$achbotTelegramPresentation = [
    'premium_emoji_enabled' => false,
    'premium_emoji_owner_id' => $admin, // only when the verified BotFather owner is $admin
    'premium_emoji_ids' => [
        // '✅' => '1234567890123456789', // replace with actual checked ID
    ],
    'button_styles_enabled' => false,
    'button_styles' => [
        'callback_data' => [
            // 'buySubscription' => 'primary',
        ],
        'reply_text' => [
            // '📞 ارسال شماره' => 'primary',
        ],
    ],
];
```

Use a separate policy for each bot. Turning a flag on intentionally
changes **presentation**, so requires owner approval and a safe test bot.
For owner-subscription packs set `premium_emoji_owner_id` to the verified
positive integer BotFather owner ID in the private policy. It can differ
from the installation administrator. Omit the key to preserve the existing
provider-only path for bots using Fragment. Telegram enforces eligibility.
Bot API IDs are decimal strings;
use `getCustomEmojiStickers` with an authorized test token to verify
availability and the intended Unicode fallback before enabling.

### Solar coverage

The [Solar pack index](https://github.com/AChWorks/ach-telegram-emoji/blob/main/packs.json)
and [glyph names](../tools/solar_glyphs.json) are inputs to the
deployment workflow. Use a trusted local checkout of the pack index.
The generator reads the verification bot token from standard input, checks
the exact sticker IDs, packs, color behavior and alternatives with Telegram
and writes a private JSON map. Keep generated output outside the web root.
Write to a new file and replace the active map only after verification.

```sh
umask 077
python3 tools/solar_icons.py "$PACKS_JSON" < "$BOT_TOKEN_FILE" > "$NEW_SOLAR_MAP"
```

Merge the verified keys into the instance policy using
`array_replace($achbotTelegramPresentation, json_decode(file_get_contents($mapPath), true, 512, JSON_THROW_ON_ERROR))`.
Supply the verified owner and enable Premium separately. The map does not
enable Rich screens, modify the Home palette or change transaction state.
The shared map uses `heart-hand` for 🌹 and `world` for 🏳️‍🌈. Match the
whole emoji sequence. Explicit choices still take priority and the original
Unicode remains available for fallback without rewriting stored text.
Retire pending Reply keyboards before disabling the catalog flag and restoring the previous map.

Color ordinary bodies, captions, tagged Rich labels and the Cancel Reply
button with Solar Line. Solar Outline is used on eligible Inline callbacks.
With `catalog_emoji_enabled`, use `achbotInlineButton` for a stock control,
including a fixed URL title or a label on a mixed-purpose callback. The
constructor records a leading glyph, never a destination or permission.
The transport selects a verified Outline ID and removes internal hints
before transmission. Keep icon-only controls literal. A callback shared
with names, credentials or customer data does not establish ownership.
Only Cancel can change its Reply spelling. Plain alerts, manual entities
and unsupported methods keep their original representation.

For ordinary text and captions the loader records catalog glyph positions
before substitution. The bounded request-local index stores digests and
byte positions. Never infer ownership from a matching substring. Use
`achbotCompose` for rendered fragments, and pass customer data through
the original template parameters. Untracked text, evicted positions and
old envelopes without provenance retain Unicode. For structured staff
copy, use `AdminRich\catalogParagraph` for rendered templates and
`paragraph` for arbitrary literal input. Preserve copy targets, URLs,
provider values, receipt evidence and the original customer conversation.

### Subscription expiry and renewal

When the owner key is set, a mapped outgoing decoration checks the
[owner's User flag](https://core.telegram.org/bots/api#user) through
[getChatMember](https://core.telegram.org/bots/api#getchatmember) in that
owner's private bot conversation. This is a conservative presentation hint.
It cannot discover bot ownership. Confirm private lookup support on the
target bot before rollout. An invalid configured ID, missing Premium flag,
wrong identity, unavailable lookup or lookup timeout keeps the original
Unicode labels, body and captions, with independent button colors intact.
The check never uses the customer's Premium state. Inline icons have no
alternative-text field, so the choice is made before transmission.

Only changed emoji presentations need a lookup. It has a two-second timeout.
The boolean is reused for 30 seconds in the same PHP execution and, if APCu
is enabled, across workers sharing that cache. Without APCu the first such
send in each new request can incur a lookup. Respect a longer retry hint
on failed probes within the same cache. The next fresh positive observation
restores the pack automatically. A cached positive may briefly outlive the
subscription. Silent provider stripping during that interval can leave an
inline label without its icon. Never replay a successful send or overwrite
a potentially retired keyboard. No retroactive changes to message history.
When an owner is configured, the same check covers explicit custom emoji in saved HTML
and captions. An ordinary delivery strips only canonical emoji wrappers and
keeps their original alternatives and surrounding formatting. The stored
message stays intact. Native forwards and copies retain Telegram semantics.

### Operator choices and delayed delivery

- Send the desired custom emoji in the existing editor. Text, captions,
  start copy and formatted answers keep Telegram entities. For literal
  labels, the existing parent mutation transaction owns the separate
  `setting` entries named `emoji:<kind>:<id>:<field>`. A SHA-256 of the
  exact literal binds each byte-offset map to its source. A missing or
  mismatched map cannot supply an explicit choice. With Premium and catalog
  presentation enabled, each designated display glyph uses its explicit
  choice first, then its verified Solar equivalent, then the original glyph.
  A label without an emoji never gains one. Identical labels can use different IDs.
  This includes server and plan labels, categories, plan descriptions,
  custom menu entries, customer group names and customer-facing offer copy.
  Group name choices stay in the working or saved draft until confirmation.
  Apply or clear `emoji:segment:<id>:title` in the same transaction as the
  group revision. Membership, search and historical audience snapshots
  continue to use the existing literal values and definitions. Trial drafts carry
  name selections separately from their terms. Save them with the offer
  and resolve them for display only, outside the quote and its callback.
  When a trial name starts with 🎁, omit only the redundant template gift.
  Show claim deadlines in Tehran local time without a timezone suffix.
  Ticket history keeps the chosen category and staff reply icons bound to
  their original records.
  Reports, URL destinations, provider identifiers and financial matching
  still use the original values. Editing plain text clears its selection.
- A Rich label can carry multiple explicit choices. A new Inline control
  supports one leading custom icon with a non-empty remaining label.
  Otherwise it keeps the original Unicode text. On a combined service and
  category row, only the leading service can supply that icon. The category
  stays literal there and keeps its own selection on its separate button
  and in detail text. An explicit choice takes
  priority over automatic Outline mapping. No internal marker crosses the
  Bot API boundary. An already acknowledged keyboard remains authoritative.
- For a new broadcast or campaign stage, resolve managed text, captions and
  buttons before computing the approval token. Keep explicit staff title
  choices bound to each send_list title using the same setting sidecar.
  Template replacement moves this binding and an occurrence copies it.
  Normalize whitespace in a fresh broadcast title while carrying the
  original entity positions. Reset stale bindings on plain edits. Back
  restores the editable original. Confirmation freezes the reviewed
  representation. A new management edit freezes its text or caption at
  admission. Only an explicit replacement of an unknown keyboard can
  acquire a new purchase icon. A known keyboard always wins. Delivery
  retains the original owner eligibility and rejection fallback checks.
  Do not reinterpret previously queued content, unchanged stages, forwards
  or copies against a later map.
- Compose catalog fragments with `CatalogOffsets::join`, substitute literal
  values with `replace`, and use `appendLiteral` for untrusted tails.
  Only explicitly named fragment keys in `replace` contribute positions.
  Use `slice`, `trimmed` and `escape` when changing byte boundaries.
  Pagination translates byte positions across reopened HTML. Follow-ups
  and subscription text parts can carry an optional `catalog_offsets`
  map inside their original authenticated envelope. Only positions survive
  queueing. Pack IDs for automatic decoration and owner eligibility are
  resolved on delivery. Older packets without positions keep literal copy.
  Scope the map to one dispatch and restore it even after an exception.
  Explicitly rejected decoration can fall back once. Ambiguous delivery
  never authorizes replay. No migration or queue rewrite is required.

## Rendering contract

- A configured Unicode grapheme maps to its custom emoji ID. An enabled HTML
  text or caption gets `<tg-emoji emoji-id="...">✅</tg-emoji>`, with the
  **original emoji** left inside the tag for native fallback. HTML tags,
  attributes, entities, existing `<a>` elements, untagged `http(s)://`,
  `tg://`, `t.me/`, `www.` and other URI schemes (including VPN configuration
  links such as `vless://` and `ss://`) with encoded query strings, literal
  `<code>`/`<pre>` and existing `<tg-emoji>` content are not replaced.
- Plain text containing a mapped emoji is escaped and sent with HTML parse
  mode **only when Premium is enabled**. Literal text, identifiers, and
  copyable strings remain visually identical.
- Telegram text and captions use HTML or explicitly literal text. Incoming
  formatting entities are interpreted at their UTF-16 offsets by one shared
  renderer; user data is escaped rather than treated as markup.
- Inline buttons can replace an exact *leading* mapped emoji with
  `icon_custom_emoji_id` and can receive a mapped `style`. Existing
  callback values and actions remain unchanged. ReplyKeyboard labels are
  user inputs. In catalog mode only the stock Cancel command uses an icon.
  Accept both the original label and its exact bare spelling as cancellation,
  including when the owner loses Premium. Compare the same command in raw
  message consumers and bound text. Preserve contacts, quoted messages,
  forwarded text, formatting entities, and whitespace variants. Colors are restricted to `primary`, `success`,
  and `danger`; the default Telegram style is unchanged otherwise.
- Service payloads, financial records, Telegram callback alerts, URLs, native
  subscription/config bytes, and unrecognized methods are not transformed.

When a decorated request is **explicitly rejected** with Telegram error
400 for a button-style or entity-format error, or 400/403 for an
emoji-specific or Premium-required error when emoji were added, the original
payload is sent **once**. A generic 403 never triggers fallback. An uncertain delivery (timeout, invalid response,
HTTP 429, 5xx) is **never retried by this layer**: a previous send may have
been accepted, and the existing financial delivery journal remains authoritative.
Fallback does not mutate saved content, nor retroactively edit messages.

## Native Rich Messages

Rich Messages are an explicit content choice on the same Telegram transport;
ordinary messages are not automatically converted. Use the native
[InputRichMessage](https://core.telegram.org/bots/api#inputrichmessage)
contract with exactly one of HTML, Markdown or structured blocks. Native
RTL, tables, headings, details, media and additional supported options can
be supplied without a separate renderer or a Bot API version allowlist.

Pass a native rich array instead of an ordinary text string to the existing
`sendMessage` and `editText` helpers, or use
`sendRichMessage($rich, $keyboard, $recipient, $options)` and
`editRichMessage($messageId, $rich, $keyboard, $recipient, $options)` for
additional native fields. For example, a caller-owned table can use
`['html' => $trustedHtml, 'is_rtl' => true]`. Escape dynamic literal HTML
values exactly once; never interpret administrator/customer data as markup
merely because rich content is available. For an exact owned transient
screen, pass the native rich array instead of a regular HTML string to
`AchBot\Telegram\Conversation\replaceTransient` (the ordinary ownership and result rules
remain unchanged). Native JSON serialization and multipart attachments use
the shared transport, including direct requests and both PHP native upload
carriers. Unspecified optional fields are omitted and boolean options
retain their value in both form and multipart requests. `sendRichMessageDraft($draftId, $rich, $recipient, $options)`
provides temporary native previews. Its ACK is not a durable sent-message
ACK; final publication is a separate explicit send.

Existing inline keyboards use the same decoration and callback ownership
rules. Regular HTML emoji conversion does not rewrite structured rich
content. The shared transport does not automatically downgrade Rich content, especially after
an unknown send/edit outcome. The provider response and exact message
identity remain authoritative. A known optional keyboard decoration rejection
may reuse the original rich request under the existing policy.

Native body button proof is available through the same authenticated
callback verifier with its explicit rich-content argument. It examines
typed RichText/RichBlock button positions, not arbitrary data keys.
An existing markup-only route retains its current proof and retirement
contract: clearing an inline keyboard cannot revoke a button inside rich
content. A route that uses body buttons must own its content retirement,
business authorization and recovery. No visible route is automatically
migrated. This outgoing capability does not implicitly interpret incoming
rich documents as typed text or persist rich broadcast/financial content.
Those durable workflows must qualify their own rich payload and lifecycle
before activation; real endpoint and device rendering remain separate
acceptance evidence. No new database fields or installation flags are required. Visible migrations require
their own approved design.

### Cross-client Rich layout

Use [CustomerLayout](../src/Presentation/CustomerLayout.php) for existing
and new customer Rich views. Choose the element by its role at the source.
Keep `is_rtl=false` so table columns and action rows keep their physical
order. Staff reports retain their [own document order](#staff-admin-reports-and-policy-summaries).
Leave stored templates, ordinary text and caller-supplied Rich documents intact.

| Element | Placement |
| --- | --- |
| Persian heading, instruction, warning or description | Use one compact borderless table with a separate right-aligned cell in its own row for each authored line. Bold existing titles. Keep titleless views titleless and preserve native disclosure summaries. |
| Fact pair | Send the value first and the right-aligned label second. Center short amounts, counts, limits, IDs and network codes. Right-align names, explanations and multi-line offer breakdowns. |
| Date and time | Center in one cell. Put each on its own line between two LRM marks. Preserve local time and precision. Omit the timezone suffix. |
| Standalone card, URL, address or configuration | Use one full-width left-aligned LTR cell per value. On multi-card invoices preserve source order and a separate copy target for each configured card line. Keep holder text separate. Preserve URL actions as buttons. |
| Method rewards comparison | From the right, show payment method, gift and resulting credit. Center the two number columns and put the unit once in each numeric heading. Keep any conditions visible. |

For Persian content, including mixed Latin runs, start each display line
with LRM + RLI + RLM and close with RLM + PDI before the line break.
Keep generated digits ASCII. Join a generated amount and unit with a
nonbreaking space. Keep an LRM outside standalone copy buttons or code.
Never insert display marks into clipboard values, URLs, IDs, credentials,
operator copy or callback data. Preserve explicit emoji, Unicode alternatives,
eligibility, action order and evidence. Measure the final blocks including
marks, table rows and disclosure content before sending.

Leave native disclosure summaries in place. Telegram clients position the
summary and chevron independently of the cells inside. Do not enable page
RTL or pad titles to move the chevron. This can mirror otherwise correct
columns, controls and credentials differently across clients. Revisit the
title placement if independent alignment becomes available.

Check Android, iOS and Desktop with narrow widths and large type.
Exercise mixed Persian and Latin warnings, grouped amounts, date rollover,
long links, multiple copy targets, Premium fallback, Back and stale actions.
Compare clipboard bytes and returned markup separately from device rendering.

### Customer Home

Set `rich_home_enabled` to true in the private presentation policy to opt
into the approved Rich Home. Leave it off to retain the ordinary keyboard.
No schema change is required. Repeat start, Home navigation and cancellation
use the existing menu for the current actor. Route standalone returns through
`Home\navigate` after the editor owner commits. A separately delivered
receipt recovery notice suppresses a second cancellation. Back to an
existing parent preserves that parent and its context. The single first-start welcome
packet, notices carrying a keyboard and durable evidence keep their original
contracts. Standalone Home has no menu heading or divider. It starts with the introduction on repeat start. A blank
line separates its visible first paragraph (the slogan) from the initially
closed details. Home navigation reuses that same slogan in a borderless row
without the details. A single paragraph stays visible in both views.
Both variants keep the current actor's decimal Telegram ID
as a native copy button in its own table. Check both the visible ID and
the exact clipboard value against the private chat. Earlier signed code
spans continue to work. The ordinary presentation retains its code span. An actual editor
cancellation suppresses the entire introduction, including the slogan,
even when triggered by /start. Show the notice once, either in the
message or on the separate reply-keyboard removal. The legacy identity footer is
removed only when it matches the current actor and the catalogue label.

Keep using the existing start-message editor. On opted-in installations,
supported Telegram formatting is saved as a Rich paragraph template in
the same setting. It retains unresolved placeholders, inline formatting,
web links and explicit emoji with their alternatives. User input cannot
supply menu actions. Existing plain text and HTML need no migration.
The ordinary view is derived from the template. The separate return
message still applies to ordinary navigation. Unsupported formatting
(e.g. preformatted blocks), an unsupported menu or an oversized document
uses the ordinary keyboard. A definitive Rich
rejection (400 or 404) may also fall back on this screen. Never repeat
an uncertain send or retire a source on that basis.

Eligible trial, purchase/subscriptions, wallet/account and learning/referral
lead the menu. Other role, utility, custom and support rows keep their
actions. Trial uses `success` and purchase uses `primary`. Other buttons
use the client theme. Only disposable Home bodies qualify for Home callback
proof. The action must also be present on the actor's current menu. Trial
confirmation still requires its own original proof and business checks.

For the subscription-backed Solar icons set `premium_emoji_enabled`, the
verified `premium_emoji_owner_id` and `home_icons` in that same policy.
Use the **exact original grapheme** as the key for approved icons in
the introduction and labels, including both ends of paired decorations.
Use the semantic key `identity` for the ID card to keep it distinct from
support tickets. Use the `requestAgency` key for Solar Line user-add on the agency
request. Its handshake fallback shares a glyph with the agency panel
but the two actions have independent icon choices.
Each value contains a decimal string `id` and the sticker's own `emoji`
from getCustomEmojiStickers. Use text-color Solar Default gift and
shopping-bag-1 on the two colored actions and Solar Line
icons for the remaining labels. Verify the returned document and text
color on a dedicated test bot. Do not publish private installation mappings.
Custom menu labels use the managed rules above. Missing mappings, unavailable owner Premium
or rejected emoji retain the original catalogue glyphs even if a sticker
uses a different alternative. See [subscription expiry](#subscription-expiry-and-renewal).

### Customer account, guides and subscription details

Enable `rich_customer_enabled` separately from Home in the private bot policy.
Account shows balance, a copyable numeric ID, counts, name, username and
a phone row in the same table. Center compact values and keep long names
and explanations right-aligned. Copy the bare username only if present.
Omit the @ prefix when there is no username, including in ordinary Profile.
Keep the six actions and highlight recharge in blue on Rich Profile.
Preserve masking and verification status, including the unregistered state. Guides keep configured link labels, order and destinations as
URL buttons in the body. Back remains an Inline action. Empty or unsupported
link sets keep the original keyboard.

Customer subscription details reuse one authorized provider observation.
Only the two informational time and volume rows move into the facts table.
Use the remaining Inline rows verbatim, including eligibility, pairings,
labels and callbacks. Manual renewal is blue. Automatic renewal shows
the current consent, green for on and red for off. Deletion stays red.
Center short status and catalogue values, and right-align long or multiline
text. Keep document RTL off to preserve the approved row order.
Use [visible credentials](SUBSCRIPTION-PRESENTATION.md#current-subscription-detail)
from the same observation before applying the ordinary text budget.
Staff, multipart and unsupported views keep ordinary presentation. A definitive 400 or 404 can fall back
to the ordinary route. Never replay an unknown outcome.

For new purchases, trials and other new subscription deliveries, use the
[same customer layout and credential rules](SUBSCRIPTION-PRESENTATION.md#new-subscription-delivery).
Validate copy payloads separately from visual markers and test both QR sources.

For marked Rich labels, `rich_label_icons` maps an original grapheme to
the verified Solar Line sticker's string `id` and `emoji` alternative.
`inline_emoji_ids` maps each prefix to a verified Solar Outline string ID.
Choose text-color stickers for contrast on both glass and colored controls.
For source-owned actions registered in `ownedInlineAction`, this optional
Inline override takes precedence over `premium_emoji_ids` on
ordinary messages, Rich messages, media and markup edits. It never decorates
the surrounding text or Reply keyboards. Only explicitly marked stock or managed URL labels qualify. Keep arbitrary
dynamic captions literal. Register only actions whose captions are owned by the bot. Home-specific labels still
use `home_icons`. Verify owner eligibility and returned button icons and
test Unicode fallback before customer activation.

### Customer checkout, plan details and trial terms

The same opt-in customer policy applies to existing single-page plan
details, checkout selectors and trial terms. Preserve titleless views,
visible conditions, original wording and Inline rows. Keep navigation,
multi-page descriptions and direct activation paths intact. Put optional
descriptions in a closed disclosure. Show the claim deadline separately
from service duration, using Tehran time without a timezone suffix.
Keep native callback alerts. Successful trials point to «مشاهده اشتراک‌ها».
Unavailable offers suggest checking Home without promising a trial or
bypassing the original campaign, round, exclusion or eligibility checks.

Use only the verified quote and eligible methods, in menu order. Preserve
the actual plan label. For unit gifts, show base, gift and final values
per subscription, in separate duration and volume columns with the row
label on the right. Keep order quantity, initial price, campaign savings,
code savings and the payable total distinct. Identify method-specific
allowances and totals. When space is tight, the HTML fallback can share
identical terms across adjacent method labels or state the base, currency
and reward conditions once. Put optional reward titles in the description
when necessary. Show a future Wallet reward as contingent on successful
service, separate from checkout savings.

Keep the amount and coupon guidance when no method is available and
omit the instruction to choose one. Keep free confirmation and use the
actual action label in a discounted checkout. Show unlimited volume for
a verified unlimited catalogue plan, purchase or renewal. An absent add-on
dimension carries no such label. Identify the original subscription in
the renewal warning and newly generated add-on results when verified.
Do not rewrite stored delivery packets.

The primary admin sees the ordinary customer price in the standard
purchase list, including applicable catalogue promotions. Evaluate audience,
history and availability for that same account. Keep the admin's actual
free price in details, confirmation and payment. Preserve all other
buyers’ effective prices.
Answer a standard purchase callback once the local draft result is known.
On failure send the existing error as the sole alert, or as a message
when the buyer entered a name or quantity.

A selector keeps its existing owner, lease, replacement and acknowledgement
rules. Record the digest of the accepted presentation. Build checkout
descriptions in full for Rich Messages under their native text and block
budgets. Reserve space for all required facts before fitting optional
descriptions independently in the ordinary HTML version. Keep HTML available
for unsupported content, budget overflow or definite content rejection.
Missing targets stay with the route owner. Never repeat an ambiguous send.

### Customer payments, status and wallet top-ups

Use the same opt-in and [cross-client layout](#cross-client-rich-layout)
for initial views, edits and explicit recovery. The [payment lifecycle](PAYMENT-UX-LIFECYCLE.md)
owns admissibility, deadlines, evidence, references and actions. Build
customer receipt status at delivery from verified facts. Keep stored
packets, staff notices, media captions and short callback answers unchanged.

- Show payment destinations only on the active pinned invoice. Give each
  nonempty bank line a separate left-aligned copy target. Keep raw digits
  separate from display grouping. Keep crypto amounts, networks, addresses
  and warnings together. Refer to «ارسال رسید بانکی» by its full name.
  Request the gift-card image once on the photo invoice. Keep the separate
  typed-code flow for invoices issued with that evidence type.
- Put the state and next instruction first. Keep IDs independently copyable.
  Distinguish receipt review, recorded funding, fulfillment and delivery.
- Compare only offered methods in three columns, showing method, gift and
  resulting credit from right to left. Keep terms visible. Show the actual
  credited total and resulting balance only from the verified ledger
  projection. Preserve pending and released explanations.

### Partner panel, notification settings and Wallet rewards

Use the same customer opt-in. Keep the partner introduction and advice
visible around the existing purchase count and two Jalali timestamps.
Reuse the original count and date precision. Only Back remains actionable.
Highlight the advertising preference, including reactivation by an admin.
Keep the essential-message explanation visible, the revision-bound toggle
and Back in place, and the separate one-tap opt-out unchanged.

For confirmed gift codes, recovered top-up bonuses and service rewards,
show the credited amount and the balance recorded after that entry.
Project only a verified customer packet matching the original ledger facts
and current template. New standalone service rewards and recovered
top-up bonuses use a single Home button (`labels.home`, `evidenceHome`)
that opens a new message and leaves the credit intact. Gift codes retain
Back to `myInfo`. Both Rich and ordinary delivery reuse the stored keyboard.
Keep previously queued controls, pending notices and staff reports intact.
Never update stored delivery evidence or retry an uncertain send.

### Renewal, referral and adjustment notices

Use the customer opt-in and the original verified facts. A successful
automatic renewal keeps the subscription details action, copyable login
and payment reference, amount, recorded balances and service terms.
For insufficient funds, emphasize the shortfall and keep the disabled
state, reactivation guidance and both actions visible. Never substitute
a later balance or recalculate a renewal at dispatch.

Show only the inviter's credit and balances for a purchase referral.
A manual adjustment identifies the direction, amount and signed resulting
balance. A purchase refund shows the operation ID, retained and cancelled
counts and actual wallet refund. Keep concise closure and other refund
messages ordinary. New customer referral, adjustment and purchase refund
notices use one evidence-preserving Home button. Keep staff reports,
previously stored keyboards, parse modes and original delivery parts intact.

Expiry warnings stay lightweight. Use the same observation and clock as
the [scheduled lifecycle](UNIFIED-SERVICE-MANAGEMENT.md#scheduled-lifecycle-and-capacity).
Distinguish less than 36 hours or 0.5 GiB from exhausted time, volume or
both. An ended boundary takes precedence over a near-end warning.

### Service availability

Use the customer opt-in and [cross-client layout](#cross-client-rich-layout)
on the existing shared stock screen. From the right, show server and plan
names aligned right and «ظرفیت مشترک سرور» centered with its unit.
When several plans use the same server, explain that the repeated capacity
is shared across those plans. Preserve the title, saleable plan order and
one Back action.
An empty catalogue retains the headers. Keep menu visibility and callback
eligibility separate. Reuse the same snapshot for the ordinary keyboard
if the document exceeds budget or Telegram explicitly rejects the format.

### Customer subscription and ticket previews

Use the [cross-client layout](#cross-client-rich-layout) and customer opt-in.
For an external subscription, replace only the seven informational pairs
with the same verified facts. Center short values. Keep the exact expiry
and show positive partial days in hours, minutes or less than one minute.
Preserve unlimited and on-hold states. Tell customers to add only their
own subscription and choose the renewal plan afterwards. Keep Add and Back.
Never include the submitted link or token in the preview or callback.

Both ordinary and Rich actions belong to one stored preview of one actor.
Replace the action on every new preview, consume the staff selection action
when entering recipient input and issue a fresh confirmation for that
recipient. A superseded or unbound button should direct the actor to the
latest preview without importing or clearing it. The existing transaction,
role, provider proof and duplicate checks still own attachment.

### Optional structured labels and navigation rows

Use the existing private per-bot policy. In a PHP structured document,
wrap **only the intended display label** in
`new \AchBot\Telegram\Presentation\RichLabel($label)`. Load
`src/Telegram/Presentation.php` before construction. Use `Authored::rich` for designated operator names. Leave customer names,
identifiers, raw configuration, code, links and incoming content as ordinary values.
Only explicitly marked labels are eligible for native
[custom emoji](https://core.telegram.org/bots/api#richtextcustomemoji).
The original grapheme is the alternative text. Include it when sizing the
document with the shared block budget. Native HTML, Markdown, serialized
JSON, ordinary unmarked blocks and existing entities remain unchanged.

`\AchBot\Telegram\Presentation\richButtonRows($rows)` accepts the
**undecorated** inline row list of an approved navigation screen. It marks
its labels and preserves grouping, action bytes, URLs and explicit styles.
The producer remains responsible for trusted destinations and authorizing
each action. Only pass rows whose labels may be decorated. If any row
cannot be represented by this callback/URL projection (including more than
[eight buttons](https://core.telegram.org/bots/api#inputrichblockbuttons)
or an unsupported action), it returns `null`. Keep the complete original
keyboard in that case. Check the combined block/text budget before sending.
Do not present the same action twice. Existing callbacks remain inline-only
unless their route qualifies body ownership and retires the content itself.

The shared dispatch resolves marks for native send, edit and draft. Keep
the document in memory until dispatch. Earlier JSON serialization resolves
marks to literal text, which is also the exact original for a single
definitive decoration rejection. Unknown outcomes never trigger a second
send. Exact-markup edits preserve their controls. No screen opts in by
default. Before enabling a pack, verify the approved ID strings and Unicode
fallbacks with [getCustomEmojiStickers](https://core.telegram.org/bots/api#getcustomemojistickers).
Compare returned entities and actual rendering on the authorized QA bot.
An acknowledged send can still show only Unicode. Check each intended chat
type separately against [Telegram eligibility](https://core.telegram.org/bots/api#html-style).

### Staff statistics overviews

The three statistics overviews use a shared native structured-block
projection in `src/Presentation/Statistics.php`. Report calculations,
permissions and callback ownership remain with their existing producers.
Sales, user and subscription tables are RTL, compact, striped and bordered,
with centered value/metric columns in the approved reversed order and bold
values. User metrics retain their emojis; sales and subscription metric
emojis remain in their first groups, with managed server and plan names retaining
the full original text and a separate ID suffix. Sales opens the first two groups and collapses the
remaining six; subscriptions opens the first two and collapses the remaining
two; users opens both. Section and action emojis remain. Top-50 and other
detailed ranking, plan, agent and payment lists use native structured tables;
the short custom-date summary retains its existing presentation.

Use structured RichBlock tables for these overviews rather than long HTML
tables: actual Telegram QA returned incomplete HTML rows despite a successful
ACK, while the corresponding structured requests returned every cell.
Paginate by the native text and block limits (including nested details and
table rows), repeating the title, section and headers as needed without
splitting facts or truncating names. Dynamic RichText values are literal,
with automatic entity detection disabled. Named empty sections are explicit.
Every page retains its original actions and Back; shared transient editing,
authorization, and exact callback proof remain unchanged. Native API
readback is distinct from installed callback and device-rendering acceptance.

### Staff admin reports and policy summaries

The shared literal primitives in `src/Presentation/AdminRich.php` provide
native RTL headings, paragraphs and compact tables for the approved admin
payment-policy, statistics, promotion, broadcast, storage and attention
screens. Domain producers retain their original calculations, authorizations,
drafts, approval controls and navigation. Use literal structured text for
dynamic names and identifiers; only bot-owned HTML templates may be converted
to literal paragraphs. Keep short prompts, tracked financial evidence and
confirmation flows in their appropriate existing presentation.

Campaign and broadcast administration uses the data on each screen to
choose the layout. The sales list keeps its introduction, a centered table
(campaign, status, discount or benefits, deadline), Tehran date note and
selection hint. The short ended label is local to this list. Stage selection
pairs a stage with its time and state. Dispatch and automation lists associate
the title with its type and status. Only item navigation uses a callback
inside the row. Match the exact callback in the original bot message and
retain the actor, role, cursor, revision and editor checks. A body button
cannot authorize approval, pause, archive or any other lifecycle change.
Keep general actions under the message.

Separate current capacity from draft values and stage admission from
Telegram delivery. Report checkout effects only when configured. Present
the operator's button label separately from its action and destination.
Keep long URLs out of comparison columns. Oversized private explanations
use the shared Rich budget, repeat item context and require every preceding
page to be acknowledged before emitting the final controls. Customer content
and its keyboard are still previewed separately. Preserve original approval
and consent checks.

Policy previews distinguish mandatory rules and alternative access paths.
Saved detail and quick numeric-ID exemption previews are Rich Messages;
quick exemptions change only a selected simple access path. Use full-width headings for rule identity and
status and separate paragraphs with stable coordinates for nested conditions;
AND/OR, comparison units and the complete literal path name remain explicit.
Selected-customer summaries show the distinct count and up to the last ten
numeric IDs in stored order, one per line, without names; this is a
display-only summary, never a selection or access limit. Other audience
approval previews and the full selection editor retain complete membership.
Ranking, plan, agent and payment lists are packed directly into native Rich
tables, not pre-chunked at legacy text-message sizes. The shared presentation
budget counts text (32,768 characters) and blocks (500, including table
rows); long reports repeat headings and table headers, and long previews
repeat section/item context, without dropping data. Meaningful interactive
history pagination and existing controls remain intact. Date and time may
occupy separate lines for RTL readability without changing their value or
timezone. Delivery acknowledgment, processing cursor, unknown outcomes
and attribution remain distinct.
Storage estimates describe logical records or allocated space, not a
guarantee of reclaimed disk capacity. No schema or configuration flag is
required.

## Message ownership

Owner, Manager, Operator and Support have distinct established capabilities.
Only the primary Owner ID belongs in private configuration; other staff
are managed in the bot. Report receiving does not grant authority; genuinely
authorized staff retain approved manual receipt review. Static Persian copy
belongs to the two [audience catalogs](../messages/README.md); instance
branding, welcome, purchase text, channels and settings remain persisted.
The acting operator receives the applicable report independently of optional
notification preferences; automatic confirmation has no invented actor.
Report deduplication, original effects and recovery are owned by the
[reporting architecture](WALLET-FIRST-ARCHITECTURE.md#reporting-and-sales-projections).

The transport renderer is not authority to delete history. Preserve all
human-authored input and retained evidence, including original invoice facts,
admitted receipts, subscription information, support conversations and reports.
After committed explicit cancellation, or once a customer receipt status is
acknowledged, exact obsolete bot-owned payment instructions can be retired
without removing actual financial evidence. Old controls remain revoked even
when Telegram refuses physical cleanup. Genuine original-payment review uses
its separate notice and recovery path; see [payment checkout and message
lifecycle](PAYMENT-UX-LIFECYCLE.md).
Opening a case from staff evidence creates a separate workbench; navigation
inside that workbench may edit it. Transient bot-owned navigation must be
retired only by verified identity;
a successful send, a successful edit, a definite missing target, and an
unknown delivery are distinct outcomes. First start displays only the configured or default welcome with the ordinary
menu keyboard. Repeat /start displays the start message; Home displays the
return-home message, including typed Back/Home. The existing instance-content
resolver preserves valid configured HTML; an unset or oversized rendered
welcome uses the default (the current rendered boundary is 3800 UTF-16 code
units, with the existing editor input boundary of 3000). The outbox separately
supports multipart delivery of staged messages, with the keyboard on the final
part; this does not bypass instance-content resolution.
The approved shared refresh/link-change advice retains both auxiliary-link
and QR instructions unconditionally.

## Support conversations

The authenticated `bot.php` request calls `achbotSupportRoute` in
`src/Support/Routes.php`; these modules are not independent HTTP/CLI
entrypoints. `Tickets.php` owns ticket/editor transactions and source
identity; `Categories.php` owns category management; `QueueAndHistory.php`
owns scoped lists, history and attachments; `Presentation.php` renders
messages; `Notices.php` owns durable private recipient intents. Preserve
the router's ordered handling and current actor/role checks.

In the customer list, group subject and category in two rows above the
author and full literal last message. Keep authored emoji scoped to their
fields. Preserve closed actions, five-item pages and the original multipart
fallback with controls on its last part. Staff lists, photos, attachments,
history and private notifications keep their original delivery paths.

Tickets use `chats`, messages use `chats_info`, categories use
`TICKETS_CATEGORY` settings, and active editor state belongs to the
current user record. Verify the current support and Telegram rendering
contracts using [CI validation](CI-VALIDATION.md) when changing them.

The support router owns category selection, private typed title/body/reply,
staff categories, scoped queues, history/attachment access, closure and rating.
A ticket and its first message commit together. Subsequent messages serialize
with closure on the ticket row; a customer reply marks it awaiting staff, a
staff reply marks it answered, and closure cannot be undone by a late reply.
Each current inbound text/photo retains its original private chat/message ID;
legacy history remains readable with unknown identity left NULL. Literal text
that resembles photo JSON is not classified as media.

The existing sealed operational followup journal records the private original
audience in the same transaction as each accepted message, closure or rating.
No public report channel receives conversation content. Current recipient
authority and preference are checked independently at dispatch; known
non-application may retry, unknown sends are not repeated automatically.
Acknowledgement means accepted by Telegram, not read by the recipient.
Long text/captions are split without discarding content; history and queue
views share scoped rendering and deterministic bounded pages. Pagination
reflects current queue state, not a frozen historical snapshot.

Only disposable prompts may be removed best effort. Typed input must belong
to the actor's current editor, not a callback's message text. Support
cancel/menu navigation consumes only its matching editor and clears its draft,
without deleting the original conversation or erasing a newer unrelated
editor. The reply-keyboard removal and inline menu are separate Telegram
payloads where required. A successful registration notice describes durable
registration, never unconfirmed delivery.

## Canonical HTML ownership

Use HTML templates and escape untrusted dynamic text exactly once with
`achbotMessageHtml()` or `htmlspecialchars(..., ENT_QUOTES |
ENT_SUBSTITUTE, 'UTF-8')`. Do not escape trusted tags a second time.
Plain button labels, callback data, callback alerts and raw configuration
bytes are not HTML. Intentionally authored instance templates retain their
HTML contract. Stored checkout plan/category titles and descriptions are
literal data; the renderer escapes them exactly once and replaces template
tokens in one pass without interpreting tokens inside dynamic values.
Render the purchase template and the instance purchase note separately; append
the rendered note only after substituting checkout-owned tokens, preserving
literal token-like strings in the note and its HTML attributes.
Broadcast jobs store raw text for history and rendered HTML
for execution; edit jobs do the same. Historical pending jobs are not replayed.
The broadcast worker reserves each recipient in the existing durable cursor
before dispatch. Recipient-specific rejection, malformed or missing response,
transport exception, and a failed local ACK record do not discard later
recipients. An interrupted job resumes at the next unclaimed recipient under
the existing exclusive Cron lease, without a fixed stale-worker wait. Never
replay an uncertain dispatch, including a crash between claiming and sending;
a message may be omitted if its outcome cannot be established. Only a positive
integer message ID from an accepted Telegram response is recorded in
`bc_messages`; this is API acceptance, not proof of reading or receipt by the
person. Record actual unpersisted ACK IDs and failures in the private error log.
A failed database claim cannot authorize sending; failed audience/ACK reads
cannot claim an empty successful completion. The next admitted Cron tick can
recover after the database is available.

Disable URL cards with `link_preview_options.is_disabled=true` on every
text broadcast, including pending text, its private preview, formatting
fallbacks and subsequent text edits. Preserve the URL and exact buttons.
Media, copy, forward and unrelated messages keep their own transport rules.

A definite 429 defers the exact broadcast recipient and persists the
earliest retry in `send_list.updated_at`. The two bulk lanes respect a
shared cooldown, even if the source is cancelled or cleaned. A proven
pre-send failure delays only its own dispatch. Preserve the 400-row budget
and normal pacing. Use [the bounded dispatch policy](SALES-PROMOTIONS.md#dispatch-timing-and-recovery)
for fair selection, short waits, backoff and the shared Cron deadline.

Dispatch and live progress use the same current audience predicate. The
remaining count is eligible rows after the durable cursor, not current group
size minus ACK count. At completion count unique recorded positive message
IDs for that broadcast only, independent of current audience. Persist
completion before the optional approved admin report; distinguish processing
completion from Telegram acceptance and exclude unconfirmed sends. Cancellation
cannot be reopened and failure of a report cannot restart customer sends.

Management-job admission serializes on the completed broadcast row. A
current staff editor generation, queued edit, and intended raw/HTML text
commit together; a failed admission cannot leave an independently queued
edit or consume the editor. Concurrent submissions of the same active
action reuse the existing in-progress result rather than create a second job.
A stale typed edit cannot authorize a new job.
Title registration creates the initial draft and the exact content editor in
one transaction. Initial content and editor consumption also commit together;
stale input, role changes, and cancelled drafts cannot admit new content.

For a bound inline Broadcast editor, authenticated webhook entry holds a
database-session lease scoped to the actor/installation through transition,
Telegram projection, replacement binding and previous-control retirement.
Openers, sibling actions on an editor-entry card, and updates consuming the
active editor use a fresh actor row after acquisition. Every authoritative
webhook actor snapshot, including registration and phone confirmation
readbacks, passes the same admission after local writes/locks finish.
An already owning session reuses its lease without another acquisition
or shutdown release. Other independent conversations do not wait for this lease. The database's existing session
lock-wait setting governs acquisition; the lease is not an authorization
check, persistent registry or InnoDB transaction across HTTP. A replacement
ACK must pass the exact step/temp conditional binding before retiring the
old prompt. If binding is lost, do not retire either target based on the
lost generation. Unknown remote results are not retried; a local session
lease does not establish remote exactly-once delivery.

Pin/unpin/delete/edit jobs use the same lease, claim and pause/finish
checkpoints, independently of the send queue. They also continue past a
recipient-specific failure and resume from the next unclaimed message
after interruption. Message actions and broadcasts share one time budget.
Report worker exceptions to the coordinator. If a known wait cannot be
saved, stop new bulk claims for the turn. Keep scheduled admission,
maintenance and remaining Cron jobs independent. Confirmed pin/unpin/delete outcomes
update the corresponding exact message flags and existing action counter
in one local transaction; an edit ACK must identify the original message
or confirm the identical edit via the shared Telegram no-op classifier.
Unconfirmed actions are not blindly replayed. An unpin always contains
the original message ID (never the latest-pin fallback); delete directly
targets that same message. The existing `bc_jobs.offset` uses the full
unsigned BIGINT domain of `bc_messages.id`; PHP preserves decimal strings
and SQL compares unsigned integers exactly. A claim with SQL conversion
warnings cannot authorize dispatch. Pause and completion change state
without rewriting the persisted cursor. `send_list.offset` continues to
match `users.id` without a schema change. No unrelated message or new
worker is required. Historical raw edit jobs and jobs without an eligible
completed source are not executable and cannot starve valid queued work. Explicit blocked/deactivated user responses may
update the ordinary user step, preserving bans and protected admin
workflows; other 403 responses do not label a user as blocked.
A contradictory HTTP/Bot API acknowledgement or rejection cannot authorize
a formatting retry in ordinary or multipart sends.
Support history stores original literal content, and live sends render
Telegram entities without modifying the incoming text.

## Validation

`php tools/test_post_v9_telegram_presentation.php` exercises the
transport identity, formatting, keyboard and known-rejection fallback
without a real Telegram request. Current catalog and wire/HTML parity
fixtures are part of [CI validation](CI-VALIDATION.md). HTML conversion and acceptance are tracked in [#209](https://github.com/ach1992/freedom-shop/issues/209).
Any visible change or real transport activation needs separate approval.

### Local conversation ownership and original user events

Use `AchBot\\Telegram\\Conversation` for current private input identity, the
actor-owned editor transition and transient screen replacement. A callback's
message text is not new human input. Home/Cancel and migrated editors compare
the current actor row, step and temp before consuming a draft; protected
specialized flows retain their own mutation boundaries. A verified edit ACK
must identify the target, or prove an identical numeric-message no-op.
A definitely missing/uneditable transient target may be replaced once;
old disposable prompt cleanup is best effort. Do not remove evidence or
introduce a global history registry. Telegram reply-keyboard removal and
inline markup are mutually exclusive; keep the necessary removal separate
where used. Callback acknowledgements use the normal Bot API transport.

For an admitted editor that sends a new prompt, pass its reply to
`retireTransientAfterSend`. Only a distinct message ID confirmed in the
actor's chat permits cleanup of the disposable screen. Keep the source
on a missing response, rejection, ambiguous result or mismatched ID.
Checkout selectors have their own registration and retirement rules.

A removed purchase action on a signed Rich Home can answer with the existing
closed-sale or unavailable-plan message only after checking the original
bot, chat, actor, message and body button. It remains rejected before
navigation and cannot consume a current editor.

When an older Home is still visible during customer text input, verified
top-level navigation retires only the actor's current disposable input
(amount, ticket, search, plan details or discount code). Check the actor,
button, step and snapshot before sending the existing removal notice.
A phone request uses its own admission and cleanup. Do not replay a
financial action, remove an invoice or close an unrelated staff workflow.
Inline-only errors must not introduce a new Reply keyboard.

For ordinary typed editors, successful completion consumes the current
actor's editor and removes its reply keyboard in the result message.
Validation failures keep the real pending editor and its Cancel keyboard.
When no editor is active, Cancel clears the obsolete keyboard and returns
Home without claiming an operation was canceled. Local settings/plan
writes and checkout draft admission consume the editor inside the owned
database transaction. Best-effort Telegram cleanup does not roll back
committed work. The generic step setter also compares current ownership;
dedicated money, evidence and Native boundaries remain authoritative.
User-role and order agency buttons have distinct callback namespaces;
order flags express a desired value instead of a replayable blind toggle.
Former ambiguous toggle callbacks are not current actions.

Current catalogue, trial, subscription-list and support navigation uses
`navHome` only on disposable screens. The shared callback verifier checks
the actual bot, private actor/chat, message ID and button before replacement;
an unproven source receives a new Home without touching the source.
Retained `mainMenu`, `evidenceHome` and payment navigation never overwrite
the original record. A fresh typed exemption cancel consumes its own
nonce and source marker without changing membership policy. A fresh typed
Home can abandon an unsubmitted direct gift through the existing gift
cancellation owner. No claimed financial/Native operation is canceled by
navigation. Manual rejection commits its reason editor with the decision;
reply keyboard cleanup is independent of the durable financial reports.
Discount creation and typed edits use the same local editor transaction
and one detail presenter. Concurrent creation of the same valid code is
serialized by code; no new schema or durable queue is required.

Closing a ticket or deciding an agency application consumes only the
actor's matching current editor in the same transaction as the decision.
If another actor already completed the target, the next matching typed
input retires the obsolete editor without repeating the effect. A failed
or unavailable lookup is not evidence of closure. Unrelated or newer
editors and retained conversation/report records are not cleared.
ReplyKeyboardRemove is sent separately from inline presentation and
is best effort after commit.

The configured invitation banner is the single shareable customer message,
whether text or photo with caption. Its existing formatting and Telegram
file ID remain operator-owned. `LINK` resolves the current actor's invitation
link; `{INVITE_REWARD}` and `{INVITE_AMOUNT}` resolve the configured invitation
gift and fixed purchase referral award as formatted numeric Toman amounts,
without a currency suffix. The operator controls the surrounding copy and
units. The same message carries Back. Only an exact acknowledged delivery
permits retiring a verified disposable entry; original evidence is preserved.
There is no secondary detail message or local image dependency. Before
upgrading an existing installation, inspect its template and explicitly
coordinate adding any desired missing variables via the existing editor
or a verified one-time content transition; no implicit runtime append,
rewrite, or truncation of configured content.

Purchase referral amount and invitation banner administration share the
source-bound editor transaction and the existing singleton setting
writer-lock pattern. The financial reader and editor use the same canonical
integer amount domain, including zero to disable rewards; no new cap is
introduced. The current actor and editor generation, exact setting row and
write result are checked before commit. The authenticated input must also
follow the editor-opening update, even when a delayed webhook reads a newly
opened editor for the same source message. Telegram's documented idle update-ID
reset does not expire a still-valid editor. The same opening-generation
decision is enforced on the locked current actor row when Cancel, Home,
admin-panel navigation or another editor actually abandons or replaces
the referral editor. Fresh navigation does not depend on deleting the old
prompt or holding settings-write permission; malformed state can be
abandoned but cannot authorize a setting save. An editor start or advance
must confirm its state transition before emitting the corresponding input
prompt; retirement of an obsolete disposable message is best effort.
Admin-panel navigation removes the persistent reply keyboard only on an
actual confirmed editor exit, independently of the inline panel edit.
Independent retained business effects keep their own ownership boundaries
and do not reset an unrelated editor. Concurrent creation is serialized
within the same database and setting type; ambiguous existing rows are not
silently overwritten or deduplicated.


Subscription search prefers a unique exact name and otherwise permits a
unique literal substring within the current authorized active order scope.
Ambiguous matches ask for refinement, not an arbitrary first result.
A refresh is a verified Native observation, never a new purchase or
rotation. Same-source rotation recovery must match both the verified
Native proxy identity and subscription URL digest. Render the proven result before claiming the exact approved
refresh/rotation success and retain both approved advice lines.

First-start admission and original customer/staff/channel packets commit
together in the existing followup journal. Ordinary Home is still available
if staging is unavailable or another request has already claimed onboarding.
The first-start flag means admission, not Telegram acceptance. The original welcome is preserved without appending the repeat-start text. Agency application controls are bound to the
original application generation; decisions revalidate that generation and
current authority and persist the original result notice in the same
transaction. The existing report audience and worker are reused. Current
recipient eligibility, classified retry and unknown-delivery handling are
the same as for other original events. No new table or timer is needed.
