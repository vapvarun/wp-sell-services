#!/usr/bin/env python3
"""Docs consistency gate for WP Sell Services (free + Pro).

Catches the defect classes that made the 1.3.0 docs untrustworthy:

  1. docs_config.json out of sync with the files on disk (orphans / missing)
  2. Broken image references
  3. Broken internal .md links, including the #anchor half
  4. Hooks documented but never fired (a dead add_action a developer will bind to),
     in reference tables AND in prose
  5. Admin paths naming a Settings tab that does not exist
  6. Duplicate publishing from the Pro docs tree

Run from anywhere:

    python3 bin/docs-audit.py            # report, exit 1 on any failure
    python3 bin/docs-audit.py --quiet    # only print failures

The Pro plugin is expected as a sibling directory; if it is missing, the Pro
checks are skipped rather than failing.
"""
import json
import os
import re
import sys

QUIET = "--quiet" in sys.argv
# --fix rewrites stale hook line numbers in place. Only line numbers: a
# citation pointing at the wrong FILE is a real doc error and stays a failure.
FIX = "--fix" in sys.argv
FREE = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
PRO = os.path.join(os.path.dirname(FREE), "wp-sell-services-pro")
DOCS = os.path.join(FREE, "docs", "website")

# Admin-path checks run over the WHOLE docs tree, not just the published one.
# docs/architecture/ and docs/qa/ are read by the people most likely to act on
# a wrong breadcrumb, and a stale tab name there rots exactly the same way -
# which is how "Settings > Payments" survived the July settings regroup in
# MONEY-FLOW.md and the QA checklist while docs/website/ passed clean.
ADMIN_PATH_ROOTS = [
    os.path.join(FREE, "docs", "website"),
    os.path.join(FREE, "docs", "architecture"),
    os.path.join(FREE, "docs", "qa"),
    os.path.join(FREE, "docs", "decisions"),
]

# The Settings tabs that actually exist (src/Admin/Settings.php::init_tabs,
# plus Branding added by Pro). Anything else in a "Settings > X" path is stale.
VALID_TABS = {
    "General", "Checkout", "Pages", "Payment gateways", "Commission & tax", "Payouts",
    "Vendor settings", "Orders & disputes", "Emails", "Integrations", "System", "Branding",
    "Features",
}

# Tab names retired by the July 2026 settings regroup. They read as plausible,
# so they are called out by name rather than lumped into "not a real tab" -
# each one has a specific successor and the message should say which.
RETIRED_TABS = {
    "Payments": "Payment gateways (gateways) / Payouts (withdrawals, clearance)",
    "Vendor": "Vendor settings",
    "Vendors": "Vendor settings",
    "Advanced": "System (site plumbing) or Integrations (outside services)",
    "Orders": "Orders & disputes",
    "Gateways": "Payment gateways",
    "Commission": "Commission & tax",
    "License": "not a Settings tab - License is a top-level page, 'Sell Services > License'",
    "Notifications": "Emails",
    "Payment Gateways": "Payment gateways", "Commission & Tax": "Commission & tax",
    "Vendor Settings": "Vendor settings", "Orders & Disputes": "Orders & disputes",
}

# Top-level items under the "Sell Services" admin menu (src/Admin/Admin.php,
# src/Admin/Pages/*, plus the Pro-only ones). These are MENU titles, which are
# not always the page title - the service queue's menu label is "Moderation"
# even though its page heading says "Service Moderation".
VALID_MENU_ITEMS = {
    "Dashboard", "Setup wizard", "All services", "Add new service",
    "Buyer requests", "Add new request", "Categories", "Tags",
    "Moderation", "Review moderation", "Disputes", "Vendors", "Orders",
    "Create order", "Subscriptions", "Withdrawals", "Analytics",
    "Audit log", "Tax report", "My notifications", "Settings", "License", "Upgrade to Pro",
    "Member reports", "Import reviews",
}

# Menu labels that used to exist, or that docs keep inventing.
RETIRED_MENU_ITEMS = {
    "Reviews": "Review moderation",
    "Services": "All services (browse) / Moderation (the pending queue)",
    "System": "no such menu - the log viewer is 'Sell Services > Audit log'",
    "Logs": "Audit log",
    "Payouts": "Withdrawals (the payout queue) / Settings > Payouts (the rules)",
    "Earnings": "Withdrawals",
    "Setup Wizard": "Setup wizard", "All Services": "All services", "Add New Service": "Add new service",
    "Buyer Requests": "Buyer requests", "Add New Request": "Add new request", "Review Moderation": "Review moderation",
    "Create Order": "Create order", "Audit Log": "Audit log", "My Notifications": "My notifications",
    "Member Reports": "Member reports", "Import Reviews": "Import reviews",
}

# Other products' settings screens - not ours to validate. Covers both
# "WooCommerce > Settings > X" and "Settings > X in the Razorpay Dashboard",
# where the third-party product is named anywhere on the line.
FOREIGN = re.compile(
    r"(WooCommerce|Downloads|FluentCart|SureCart) [>→] Settings"
    r"|Settings [>→] (Permalinks|General\b.*Anyone can register)"
    r"|(Razorpay|Stripe|PayPal|WordPress|Google|Apple) Dashboard"
    r"|Dashboard [>→] (Developers|Settings)"
)

failures, notes = [], []


def fail(check, msg):
    failures.append((check, msg))


def ok(check, msg):
    if not QUIET:
        notes.append((check, msg))


def md_files(root):
    for r, _, fs in os.walk(root):
        if "images" in r:
            continue
        for n in sorted(fs):
            if n.endswith(".md"):
                yield os.path.join(r, n)


def heading_slugs(path):
    """GitHub anchor slugs for every heading in a markdown file."""
    slugs, fenced = set(), False
    for line in open(path, errors="ignore"):
        if line.startswith("```"):
            fenced = not fenced
            continue
        m = None if fenced else re.match(r"#{1,6}\s+(.*?)\s*$", line)
        if m:
            # GitHub's rule: downcase, drop punctuation, then one hyphen per
            # space - runs are NOT collapsed, which is why a heading built from
            # "name -- description" anchors as "name----description".
            s = re.sub(r"[^\w\s-]", "", m.group(1).lower())
            slugs.add(re.sub(r"\s", "-", s).strip("-"))
    return slugs


def hooks_in_php(*roots):
    """Every hook name fired by the plugin, including multi-line do_action()."""
    pat = re.compile(r"(?:do_action|apply_filters)\s*\(\s*(?:\n\s*)?'([a-z0-9_]+)'")
    found = set()
    for root in roots:
        # A plugin bootstrap file is a root in its own right: Pro fires
        # wpss_pro_beta_rails from wp-sell-services-pro.php, and scanning only
        # src/ + templates/ made that documented filter look phantom.
        if os.path.isfile(root):
            with open(root, errors="ignore") as fh:
                found |= set(pat.findall(fh.read()))
            continue
        if not os.path.isdir(root):
            continue
        for r, _, fs in os.walk(root):
            if "vendor" in r or "node_modules" in r or "/dist/" in r:
                continue
            for n in fs:
                if n.endswith(".php"):
                    with open(os.path.join(r, n), errors="ignore") as fh:
                        found |= set(pat.findall(fh.read()))
    return found


# --- 1. config <-> disk -------------------------------------------------------
cfg_path = os.path.join(DOCS, "docs_config.json")
cfg = json.load(open(cfg_path))
listed = {d["file"] for cat in cfg["categories"] for d in cat["docs"]}
on_disk = {os.path.relpath(p, DOCS) for p in md_files(DOCS)}

for missing in sorted(listed - on_disk):
    fail("config", f"docs_config.json lists a file that does not exist: {missing}")
for orphan in sorted(on_disk - listed):
    fail("config", f"page on disk but not in docs_config.json (will not publish): {orphan}")
if listed == on_disk:
    ok("config", f"docs_config.json is 1:1 with disk ({len(listed)} pages)")

# The docs hub reads `sections` (name + folder); this audit reads `categories`.
# Two lists of the same thing, so they are held together here: one section per
# category, in the same order, pointing at the folder its pages live in.
want = [(c["name"], c["docs"][0]["file"].split("/")[0]) for c in sorted(cfg["categories"], key=lambda c: c.get("order", 0))]
have = [(s.get("name"), s.get("folder")) for s in cfg.get("sections", [])]
if want != have:
    fail("config", "docs_config.json `sections` does not match `categories` (name, folder, order)")
else:
    ok("config", f"`sections` matches `categories` ({len(have)} sections)")

# --- 2 & 3. broken images and links ------------------------------------------
img_re = re.compile(r"!\[[^\]]*\]\(([^)\s]+)")
# Relative .md links only -- an http(s) target is an external link, not a file
# this checker can resolve.
link_re = re.compile(r"(?<!!)\[[^\]]*\]\((?!https?://)([^)\s#]+\.md)")
bad_img = bad_link = 0
for p in md_files(DOCS):
    body = open(p).read()
    rel = os.path.relpath(p, DOCS)
    for m in img_re.finditer(body):
        if not os.path.exists(os.path.normpath(os.path.join(os.path.dirname(p), m.group(1)))):
            fail("images", f"{rel} -> {m.group(1)}")
            bad_img += 1
    for m in link_re.finditer(body):
        if not os.path.exists(os.path.normpath(os.path.join(os.path.dirname(p), m.group(1)))):
            fail("links", f"{rel} -> {m.group(1)}")
            bad_link += 1
if not bad_img:
    ok("images", "no broken image references")
if not bad_link:
    ok("links", "no broken internal links")

# --- 3a. the #anchor half of an internal link ---------------------------------
# link_re above stops at the '#', so a link whose FILE exists always passed no
# matter what it pointed at inside that file. That is how documentation-coverage
# kept sending readers to #wpss_pay_order_url----the-payment-handoff-seam years
# after the heading was renamed: the file resolved, the fragment never landed,
# and the reader got the top of a 1,000-line page instead of the section.
anchor_re = re.compile(r"(?<!!)\[[^\]]*\]\((?!https?://)([^)\s#]*\.md)?#([^)\s]+)\)")
slug_cache = {}
bad_anchor = anchors = 0
for p in md_files(DOCS):
    rel = os.path.relpath(p, DOCS)
    for i, line in enumerate(open(p), 1):
        for m in anchor_re.finditer(line):
            target = os.path.normpath(os.path.join(os.path.dirname(p), m.group(1))) if m.group(1) else p
            if not os.path.exists(target):
                continue  # the links check above already failed this one.
            if target not in slug_cache:
                slug_cache[target] = heading_slugs(target)
            anchors += 1
            if m.group(2) not in slug_cache[target]:
                fail("anchors", f"{rel}:{i} -> {m.group(1) or ''}#{m.group(2)} "
                                f"is not a heading in {os.path.relpath(target, DOCS)}")
                bad_anchor += 1
if not bad_anchor:
    ok("anchors", f"all {anchors} internal link anchors resolve to a real heading")

# --- 3b. links must not escape the published tree ----------------------------
# `../../architecture/FOO.md` resolves on disk but only docs/website/ publishes,
# so it 404s on the docs site. Link to the repo URL instead.
escaped = 0
for p in md_files(DOCS):
    rel = os.path.relpath(p, DOCS)
    for i, line in enumerate(open(p), 1):
        for m in re.finditer(r"\]\((\.\./\.\./[^)]+)\)", line):
            fail("scope", f"{rel}:{i} links outside docs/website/: {m.group(1)} "
                          f"-- use the repo URL, that path does not publish")
            escaped += 1
if not escaped:
    ok("scope", "no page links outside the published tree")

# --- 4. phantom hooks ---------------------------------------------------------
fired = hooks_in_php(os.path.join(FREE, "src"), os.path.join(FREE, "templates"),
                     os.path.join(FREE, "includes"), os.path.join(PRO, "src"),
                     os.path.join(PRO, "templates"),
                     os.path.join(FREE, "wp-sell-services.php"),
                     os.path.join(PRO, "wp-sell-services-pro.php"))
hooks_doc = os.path.join(DOCS, "developer-guide", "hooks-filters.md")
pro_only = set()
if fired and os.path.exists(hooks_doc):
    text = open(hooks_doc).read()
    # Only rows of a reference table assert "this hook exists". Prose that
    # explicitly flags a removed name is allowed to mention it.
    documented = set(re.findall(r"^\|\s*`(wpss_[a-z0-9_]+)`", text, re.M))
    dynamic = re.compile(r"_\{|\{status\}")

    # Pro's hooks are documented in Free's tables but fired from Pro's tree, so
    # when Pro is not checked out beside Free - which is every run of Free's own
    # CI, since Pro is a private repo - every one of them looks phantom. The
    # generated reference marks them [PRO], so use that to skip exactly those
    # and keep asserting the Free ones. Skipping the whole check when Pro is
    # absent would have turned this into a gate that passes by being blind,
    # which is the failure mode this file exists to catch elsewhere.
    if not os.path.isdir(os.path.join(PRO, "src")):
        ref = os.path.join(DOCS, "developer-guide", "hooks-reference.md")
        if os.path.exists(ref):
            pro_only = set(
                re.findall(r"^\|\s*`(wpss_[a-z0-9_]+)`.*\*\*\[PRO\]\*\*", open(ref).read(), re.M)
            )
            ok("hooks", f"Pro not checked out; {len(pro_only)} Pro-owned hook(s) not asserted here")

    phantom = sorted(
        h for h in documented - fired if not dynamic.search(h) and h not in pro_only
    )
    for h in phantom:
        fail("hooks", f"documented in a table but never fired: {h}")
    if not phantom:
        ok("hooks", f"all {len(documented)} tabled hooks are fired in source")

# --- 4a. hook names in PROSE must exist too ------------------------------------
# Check 4 only reads reference-table rows, so a renamed filter survives
# everywhere else: 1.7.1 split wpss_pay_order_url into wpss_pay_order_url_lookup
# and wpss_ensure_pay_order, and the old name stayed in four pages of prose,
# code samples and a class table - each one telling a developer to hook a filter
# that is never applied.
#
# Only names WRITTEN AS A HOOK are asserted: passed to a hook API, or sitting
# next to the words filter/hook/action/seam. `wpss_*` is also the prefix of
# every function, error code, capability and option in the plugin, and demanding
# those be fired would flag most of the docs.
HOOK_CALL = re.compile(
    r"(?:add|remove|has)_(?:filter|action)\s*\(\s*'(wpss_[a-z0-9_]+)'"
    r"|(?:apply_filters|do_action)\s*\(\s*'(wpss_[a-z0-9_]+)'"
)
HOOK_WORD = r"(?:filter|hook|action|seam)s?"
HOOK_PROSE = re.compile(
    r"`(wpss_[a-z0-9_]+)`\s*(?:\([^)]*\)\s*)?(?:and\s+`wpss_[a-z0-9_]+`\s*)?" + HOOK_WORD + r"\b"
    r"|(?:" + HOOK_WORD + r")\s+`(wpss_[a-z0-9_]+)`",
    re.I,
)
# A dynamic hook is fired as `'wpss_settings_tab_' . $key`, so the scan records
# the trailing-underscore stem. Docs name a real instance of it.
STEMS = tuple(h for h in fired if h.endswith("_"))

ghost = 0
for p in md_files(DOCS):
    rel = os.path.relpath(p, DOCS)
    for i, line in enumerate(open(p, errors="ignore"), 1):
        names = {m.group(1) or m.group(2) for m in HOOK_CALL.finditer(line)}
        names |= {m.group(1) or m.group(2) for m in HOOK_PROSE.finditer(line)}
        for name in sorted(n for n in names if n):
            if name in fired or name in pro_only or name.startswith(STEMS):
                continue
            fail("hook-prose", f"{rel}:{i} writes `{name}` as a hook; "
                               f"nothing fires it in Free or Pro")
            ghost += 1
if not ghost:
    ok("hook-prose", "every hook named in doc prose is fired in source")


# --- 4b. hook citations point at the right place ------------------------------
# The reference table cites `file.php:NNN` beside each hook. Line numbers move on
# every edit and the 6,187-line functions.php was split into src/functions/*.php
# in db27f79, so 21 rows still cited a file that is now a 43-line loader - the
# citation was decorative long before anyone noticed.
#
# This does NOT regenerate the page. The prose around these tables carries real
# judgement - which hooks are behavioural, which are template slots, which are
# internal and may change - and a generator would flatten all of it. It only
# asserts that a citation, where one is given, resolves to a line that really
# fires that hook.
def hook_line_index(*roots):
    """hook name -> set of "relpath:line" where it is fired."""
    pat = re.compile(r"(?:do_action|apply_filters)\s*\(\s*(?:\n\s*)?'([a-z0-9_]+)'")
    index = {}
    for root in roots:
        if not os.path.isdir(root):
            continue
        base = os.path.dirname(root)
        for r, _, fs in os.walk(root):
            if "vendor" in r or "node_modules" in r or "/dist/" in r:
                continue
            for n in fs:
                if not n.endswith(".php"):
                    continue
                path = os.path.join(r, n)
                rel = os.path.relpath(path, base)
                try:
                    lines = open(path, errors="ignore").read().splitlines()
                except OSError:
                    continue
                for i, line in enumerate(lines, 1):
                    # Multi-line do_action(): the name may sit on the next line.
                    window = line
                    if i < len(lines):
                        window = line + "\n" + lines[i]
                    for hook in pat.findall(window):
                        index.setdefault(hook, set()).add(f"{rel}:{i}")
    return index


# ---------------------------------------------------------------------------
# The documented REST controller count must match the code.
#
# The doc claimed 23 while API.php registered 25 (Basecamp 10239807296). Counted
# from the `new XController()` lines in the registration array rather than from
# files on disk, because src/API also holds RestController, the base class - and
# because CLAUDE.md records that counting REST any other way undercounts, since
# controllers register through this wrapper rather than individually.
#
# Not a generated document: the route tables in it carry real explanation that a
# generator cannot write. This gate just stops the headline number drifting.
# ---------------------------------------------------------------------------
api_php = os.path.join(FREE, "src/API/API.php")
rest_doc = os.path.join(FREE, "docs/website/developer-guide/rest-api-controllers.md")

if os.path.exists(api_php) and os.path.exists(rest_doc):
    registered = len(re.findall(r"new\s+[A-Za-z]+Controller\s*\(\s*\)", open(api_php).read()))
    claimed = set(int(n) for n in re.findall(r"\*\*(\d+) REST controllers\*\*|All (\d+) free controllers", open(rest_doc).read()) for n in n if n)

    if not claimed:
        ok("rest-count", "no controller count claimed in the REST doc")
    elif claimed == {registered}:
        ok("rest-count", f"the REST doc's controller count matches API.php ({registered})")
    else:
        fail("rest-count", f"the REST doc claims {sorted(claimed)} controllers; API.php registers {registered}")

# ---------------------------------------------------------------------------
# The generated hook reference must be current.
#
# hooks-filters.md is curated and gated above for phantom entries and stale
# citations. hooks-reference.md is the complete index and is GENERATED - which
# only helps if it is regenerated. Without this check it goes stale exactly the
# way the hand-maintained citations did, and a stale generated file is worse
# than a stale hand-written one because it looks authoritative.
# ---------------------------------------------------------------------------
generator = os.path.join(FREE, "bin/generate-hook-reference.py")

# The generator indexes Free AND Pro, so the committed file legitimately lists
# Pro's hooks. Regenerating without Pro checked out produces a shorter file and
# reports the committed one as stale - a false alarm on every run of Free's own
# CI, where Pro is a private repo that is not present. Freshness is asserted
# wherever both halves are available, which is any developer machine and Pro's
# own CI, since that one checks Free out beside it.
if not os.path.isdir(os.path.join(PRO, "src")):
    ok("hook-reference", "Pro not checked out; freshness asserted where both halves are present")
    generator = ""

if generator and os.path.exists(generator):
    import subprocess

    result = subprocess.run(
        [sys.executable, generator, "--check"],
        capture_output=True,
        text=True,
        cwd=FREE,
    )

    if result.returncode == 0:
        ok("hook-reference", "the generated hook reference matches source")
    else:
        fail("hook-reference", (result.stdout or result.stderr).strip() or "hooks-reference.md is out of date")

# ---------------------------------------------------------------------------
# One currency table, generated from the registry.
#
# Two hand-typed ten-row tables once disagreed with each other and with the
# 148-currency registry (Euro shown as "E"). currency-reference.md is the only
# table; every other page links to it, and it must match wpss_get_currency_registry().
# ---------------------------------------------------------------------------
import subprocess

cur_gen = os.path.join(FREE, "bin/generate-currency-reference.py")
cur_res = subprocess.run([sys.executable, cur_gen, "--check"], capture_output=True, text=True, cwd=FREE)
if cur_res.returncode == 0:
    ok("currency-reference", "the generated currency table matches the registry")
else:
    fail("currency-reference", (cur_res.stdout or cur_res.stderr).strip() or "currency-reference.md is out of date")

cur_row = re.compile(r"^\|\s*(US Dollar|Euro|British Pound)\s*\|", re.M)
for root, _dirs, names in os.walk(DOCS):
    for name in names:
        path = os.path.join(root, name)
        if name.endswith(".md") and name != "currency-reference.md" and cur_row.search(open(path, encoding="utf-8").read()):
            fail("currency-reference", "%s carries its own currency table; link currency-reference.md instead" % os.path.relpath(path, DOCS))

if os.path.exists(hooks_doc):
    cite_re = re.compile(
        r"^\|\s*`(wpss_[a-z0-9_]+)`[^|]*\|[^|]*\|\s*`([A-Za-z0-9_/.-]+\.php):(\d+)`",
        re.M,
    )
    index = hook_line_index(
        os.path.join(FREE, "src"), os.path.join(FREE, "templates"),
        os.path.join(PRO, "src"), os.path.join(PRO, "templates"),
    )
    text = open(hooks_doc).read()
    cited = list(cite_re.finditer(text))
    stale = []

    for m in cited:
        hook, cited_file, cited_line = m.group(1), m.group(2), m.group(3)
        real = index.get(hook, set())

        if not real:
            continue  # phantom hooks are check 4's job, not this one.

        # A citation is right when SOME firing site ends with the cited
        # file:line. Paths in the doc are written relative to the plugin root
        # with the src/ prefix dropped on some rows, so match on the suffix.
        if any(site.endswith(f"{cited_file}:{cited_line}") or site.endswith(f"/{cited_file}:{cited_line}")
               for site in real):
            continue

        stale.append((hook, f"{cited_file}:{cited_line}", sorted(real)[0]))

    # Line numbers in prose are stale the moment anyone inserts a line above
    # the hook, and that is not a documentation error - the doc still points at
    # the right hook in the right file. Three commits in one afternoon were
    # blocked purely by this, which trains people to reach for --no-verify.
    #
    # --fix repairs the number when the FILE still matches. A citation naming
    # the wrong file is a genuine mistake and is never auto-corrected.
    if FIX and stale:
        fixed = 0
        for hook, was, now in stale:
            was_file, _, _was_line = was.rpartition(":")
            now_file, _, now_line = now.rpartition(":")

            if not now_file.endswith(was_file):
                continue

            pattern = re.compile(r"(`" + re.escape(hook) + r"`[^|\n]*\|[^|\n]*\|\s*`" + re.escape(was_file) + r"):\d+`")
            text, n = pattern.subn(lambda mo: mo.group(1) + ":" + now_line + "`", text)
            fixed += n

        if fixed:
            open(hooks_doc, "w").write(text)
            print(f"  FIXED {fixed} hook citation line number(s) in {os.path.relpath(hooks_doc, FREE)}")
            stale = []

    for hook, was, now in stale:
        fail("hook-citations", f"{hook} cites {was}; it is fired at {now}")

    if not stale:
        ok("hook-citations", f"all {len(cited)} hook citations resolve to a real firing site")


# --- 4c. removed capabilities must not still be sold ---------------------------
# marketing/ was never scanned by this file, and that is exactly where the worst
# claims survived: SureCart was still sold on the Pro sales page and in the
# customer email sequences MONTHS after 1.6.0 removed it, and five wizard
# capabilities deliberately deleted from Pro's code in 1.7.0 were still listed as
# PRO features across five files - including the two highest-stakes surfaces the
# product has, the upgrade page and the emails a prospect receives.
#
# The docs tree carried a correct disclaimer the whole time. Nobody swept the
# marketing tree with it, because nothing checked.
#
# Pages that RECORD a removal are the point of the exercise, not a violation, so
# a hit is only a failure when the surrounding text is selling rather than
# retiring.
RETIRED_CAPABILITIES = {
    "surecart": "SureCart support was removed in 1.6.0",
    "ai title": "the AI title flag was removed from Pro in 1.7.0",
    "service template": "the templates flag was removed from Pro in 1.7.0",
    "scheduled publishing": "the scheduled-publish flag was removed from Pro in 1.7.0",
    "bulk image upload": "the bulk-upload flag was removed from Pro in 1.7.0",
    # Present but switched off, which is its own hazard: a buyer can be told
    # they have recurring billing, switch it on, and find nothing renews.
    # Pro's RecurringSettingsRenderer::is_feature_available() returns false
    # because a recurring order creates a Stripe subscription with no saved
    # payment method.
    #
    # Most pages mentioning it were already warning about exactly this - the
    # RETIRED_OK list above now recognises their wording, so they pass. What
    # this catches is a page that names the capability and says nothing about
    # its state.
    "recurring service": "recurring billing is deferred - renewals never charge, see RecurringSettingsRenderer::is_feature_available()",
    "recurring billing": "recurring billing is deferred - renewals never charge, see RecurringSettingsRenderer::is_feature_available()",
}

# Wording that marks a mention as a removal note rather than a sales claim.
RETIRED_OK = (
    "removed", "no longer", "does not exist", "do not exist", "none of them",
    "was retired", "deprecated", "not shipped", "never shipped",
    # A capability can also be present-but-off rather than removed, and the
    # docs already say so in their own words. Without these, pages that warn
    # "switched off", "not yet" or "do not buy Pro for this" were flagged as
    # SELLING the thing they are warning about - which would have had me delete
    # a page whose whole job is the warning.
    "switched off", "not yet", "deferred", "not finished", "not supported",
    "do not buy", "do not plan", "do not promote", "off by default",
)

SELLING_ROOTS = [
    os.path.join(FREE, "marketing"),
    os.path.join(FREE, "docs", "website"),
]

sold = 0
scanned_selling = 0

for root in SELLING_ROOTS:
    if not os.path.isdir(root):
        continue
    for r, _, fs in os.walk(root):
        for n in fs:
            if not n.endswith((".md", ".html")):
                continue
            path = os.path.join(r, n)
            rel = os.path.relpath(path, FREE)
            scanned_selling += 1
            try:
                lines = open(path, errors="ignore").read().splitlines()
            except OSError:
                continue
            # Judged per DOCUMENT, not per line or section. A page that says
            # anywhere that a capability was removed is explaining it, not
            # selling it - "What happened to SureCart?" spends a paragraph on
            # why it cannot work, and the Upgrading section of a release note
            # tells owners who ran it what to do instead. Both are the point.
            #
            # The failure this needs to catch is the opposite shape: a sales
            # page, comparison table or marketing email that names the
            # capability and never mentions it is gone. Those pages contain no
            # retirement wording at all, so a whole-document rule still catches
            # every one of them.
            body = "\n".join(lines).lower()

            for term, why in RETIRED_CAPABILITIES.items():
                if term not in body:
                    continue

                if any(okw in body for okw in RETIRED_OK):
                    continue

                first = next(
                    (n for n, line in enumerate(lines, 1) if term in line.lower()),
                    0,
                )
                fail("retired", f"{rel}:{first} still sells '{term}' - {why}")
                sold += 1

if not sold:
    ok("retired", f"no removed capability is still being sold ({scanned_selling} pages in marketing/ and docs/website)")


# --- 5. stale admin paths -----------------------------------------------------
# Both separators are in use across the docs: "Settings > X" in the customer
# pages, "Settings -> X" (an arrow) in the architecture and QA notes. Checking
# only one of them is how half these refs went stale unnoticed.
SEP = r"[>→]"
TERM = r"(?=\*\*|\.|,|:|<|\||\)|$| and | to | for | in |" + SEP + r")"
tab_re = re.compile(r"Settings\s*" + SEP + r"\s*([A-Z][A-Za-z& ]*?)" + TERM)
menu_re = re.compile(r"Sell Services\s*" + SEP + r"\s*([A-Z][A-Za-z&' ]*?)" + TERM)


def audit_admin_paths():
    stale = 0
    scanned = 0
    for root in ADMIN_PATH_ROOTS:
        if not os.path.isdir(root):
            continue
        for p in md_files(root):
            scanned += 1
            rel = os.path.relpath(p, FREE)
            for i, line in enumerate(open(p, errors="ignore"), 1):
                if FOREIGN.search(line):
                    continue

                for m in tab_re.finditer(line):
                    tab = m.group(1).strip()
                    if not tab or tab in VALID_TABS:
                        continue
                    if tab in RETIRED_TABS:
                        fail("admin-paths",
                             f"{rel}:{i} names the RETIRED Settings tab '{tab}' "
                             f"-- it is now {RETIRED_TABS[tab]}")
                    else:
                        fail("admin-paths",
                             f"{rel}:{i} names a Settings tab that does not exist: '{tab}'")
                    stale += 1

                for m in menu_re.finditer(line):
                    item = m.group(1).strip()
                    if not item or item in VALID_MENU_ITEMS:
                        continue
                    if item in RETIRED_MENU_ITEMS:
                        fail("admin-paths",
                             f"{rel}:{i} names the RETIRED menu item "
                             f"'Sell Services > {item}' -- it is now "
                             f"{RETIRED_MENU_ITEMS[item]}")
                    else:
                        fail("admin-paths",
                             f"{rel}:{i} names a 'Sell Services' menu item that "
                             f"does not exist: '{item}'")
                    stale += 1
    return stale, scanned


stale, scanned = audit_admin_paths()
if not stale:
    ok("admin-paths",
       f"every 'Settings > X' tab and 'Sell Services > X' menu path is real "
       f"({scanned} pages across docs/website, docs/architecture, docs/qa, docs/decisions)")

# --- 6. UI label drift --------------------------------------------------------
# Left column: names that appeared in docs but are not what the UI says.
# Right column: the string the plugin actually renders.
WRONG_LABELS = {
    "Dashboard > My Requests": "Dashboard > Buyer requests",
    "Wallet & Earnings": "Earnings & Payouts",
    # "Delivery Submitted" was on this list and should not have been: Settings.php
    # renders exactly that string as the label for the delivery_submitted
    # notification type, so a docs page naming it is right. The entry banned a
    # label the plugin itself shows, and email-types.md failed this gate for it.
    # If the STATUS ever gets described that way, catch it with the status name
    # rather than a substring that also matches the notification.
    "Recurring Subscriptions page": "the Subscriptions page",
    # The review-moderation switch is on the Vendor settings tab, labelled "Review moderation".
    "Settings > General** and enable **Moderate Reviews": "Settings > Vendor settings > Review moderation",
    "Enable **Moderate Reviews**": "Review moderation (Settings > Vendor settings)",
}
# "Settings > <Tab> > <Field>" must name a field registered on that tab. Fields are read from
# Settings.php (add_settings_field label + settings page), so a field that lives on another tab -
# "Account at checkout" documented under General - fails here.
SETTINGS_PAGE_TAB = {"wpss_general": "General", "wpss_checkout": "Checkout", "wpss_pages": "Pages"}
settings_src = open(os.path.join(FREE, "src/Admin/Settings.php"), encoding="utf-8").read()
field_tab = {}
for label, page in re.findall(r"add_settings_field\(\s*'[^']+',\s*__\( '((?:[^'\\]|\\.)+)',[^;]*?'(wpss_[a-z_]+)',\s*'wpss_", settings_src, re.S):
    field_tab.setdefault(label.replace("\\'", "'"), set()).add(SETTINGS_PAGE_TAB.get(page, page))
field_tab_re = re.compile(r"Settings > (General|Checkout|Pages) > \*{0,2}([A-Za-z][\w &'/-]*)")
for p in md_files(DOCS):
    rel = os.path.relpath(p, DOCS)
    for i, line in enumerate(open(p), 1):
        for tab, tail in field_tab_re.findall(line):
            for field, tabs in field_tab.items():
                if tail.startswith(field) and tab not in tabs:
                    fail("labels", f"{rel}:{i} puts '{field}' under Settings > {tab}; it is on {', '.join(sorted(tabs))}")
drift = 0
for p in md_files(DOCS):
    rel = os.path.relpath(p, DOCS)
    for i, line in enumerate(open(p), 1):
        for wrong, right in WRONG_LABELS.items():
            if wrong in line:
                fail("labels", f"{rel}:{i} says '{wrong}' -- the UI says '{right}'")
                drift += 1
if not drift:
    ok("labels", "doc labels match the strings the plugin renders")

# --- 6b. template counts in the overrides page must match the folder ------------
def audit_template_counts():
    tdir = os.path.join(FREE, "templates")
    allf, emails = 0, 0
    for root, _, files in os.walk(tdir):
        for f in files:
            if f.endswith(".php"):
                allf += 1
                emails += 1 if os.path.relpath(root, tdir).split(os.sep)[0] == "emails" else 0
    page = os.path.join(FREE, "docs/website/marketplace-display/template-overrides.md")
    text = open(page, encoding="utf-8").read()
    m = re.search(r"ships \*\*(\d+) templates\*\*: (\d+) frontend templates plus (\d+) email", text)
    if not m or (int(m.group(1)), int(m.group(2)), int(m.group(3))) != (allf, allf - emails, emails):
        fail("template-counts", "template-overrides.md should say %d templates: %d frontend plus %d email" % (allf, allf - emails, emails))
    m = re.search(r"(\d+) templates under `emails/`", text)
    if not m or int(m.group(1)) != emails:
        fail("template-counts", "template-overrides.md should say %d templates under `emails/`" % emails)


audit_template_counts()

# --- 7. Pro tree must not publish --------------------------------------------
pro_cfg = os.path.join(PRO, "docs", "website", "docs_config.json")
if os.path.exists(pro_cfg):
    pc = json.load(open(pro_cfg))
    if pc.get("categories"):
        fail("pro-tree", "wp-sell-services-pro/docs/website/docs_config.json still publishes pages; "
                         "Pro docs belong in the free tree marked [PRO]")
    else:
        ok("pro-tree", "Pro docs manifest is retired (publishes nothing)")

# --- report -------------------------------------------------------------------
for check, msg in notes:
    print(f"  PASS  [{check}] {msg}")
if failures:
    print()
    for check, msg in failures:
        print(f"  FAIL  [{check}] {msg}")
    print(f"\n{len(failures)} problem(s) found.")
    sys.exit(1)
print("\nDocs audit passed.")
