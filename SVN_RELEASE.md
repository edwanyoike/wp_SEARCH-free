# OzuLabs Turbo Search for WooCommerce — WordPress.org SVN Release

How to actually get a new build onto the public WordPress.org directory listing
(`wordpress.org/plugins/ozulabs-turbo-search-for-woocommerce`). This is a **separate release
channel** from everything else in this repo:

- Not the same as `git push` to this repo's own remote (that's source control).
- The only thing WordPress.org actually serves to users' auto-updates and the Add Plugins screen
  is what's in **SVN** (`https://plugins.svn.wordpress.org/ozulabs-turbo-search-for-woocommerce`),
  specifically whatever `tags/{Stable tag}/` currently points to.

Approved 2026-09-13 (review ID `APPROVED ozulabs-turbo-search-for-woocommerce/fearofbug/7Sep26/T2
13Sep26/4.2.1`), slug reserved as `ozulabs-turbo-search-for-woocommerce`, SVN commit access granted
within 1 hour of approval. This file follows the same pattern already proven out on the OzuPay Free
plugin (see `../../ozupay/SVN_RELEASE.md`) — same mechanics, same gotchas, adapted to this plugin's
own layout.

Read `../../WORDPRESS_ORG_HANDBOOK.md` §21 (if present) for the official, generic SVN mechanics
(trunk/tags/assets layout, the canonical `svn add`/`svn cp` commands). This file is the
plugin-specific procedure.

---

## Release cadence — do not rush this

**Don't tag a new SVN release right after the last one.** Reviewers explicitly flag rapid, trivial
re-releases. This plugin's approval history already involved one prior review cycle over a
trialware-pattern violation and a real `uninstall.php` crash bug — both genuinely fixed, not
just renamed. Batch several real changes before cutting a new SVN tag rather than tagging every
git-level patch bump. There is no fixed interval — use judgment, and ask the human if unsure
whether now is a good time versus waiting for more to land.

---

## Pre-release checklist

Already enforced by the PHPUnit suite (`ReadmeComplianceTest.php` et al.) and `build.sh` on every
commit — if the tree is currently green, these are already satisfied. Re-verify explicitly before
an SVN push anyway, since the SVN release may lag behind the latest git tag:

- Full PHPUnit suite clean, `php -l` clean, `composer lint` clean.
- `readme.txt`'s `Stable tag:` matches `turbo-search-for-woocommerce.php`'s `Version:` header.
- `readme.txt`'s `== Changelog ==` section holds only the most recent 1–2 entries; older history
  lives in `changelog.txt` only (this repo's own convention, enforced by
  `ReadmeComplianceTest.php`).
- Every `== Screenshots ==` numbered entry has a matching `screenshot-N.png` at the repo root —
  a caption with no file produces a broken gallery entry on the live listing.
- `WORDPRESS_ORG_SUBMISSION_REVIEW_*.md` scratch files are NOT part of the build (they're
  stashed out before `build.sh` runs, per this repo's own convention) — confirm none leaked into
  `dist/`'s unzipped contents before staging for SVN.

---

## How screenshots actually reach the Details tab (the mechanism, not just the steps)

Worth understanding before touching assets, because it explains why a screenshot push can silently
do nothing:

1. A commit to SVN is the only trigger — there's no separate publish step.
2. WordPress.org's importer reads `trunk/readme.txt`'s `Stable tag`, resolves the matching
   `tags/X.Y.Z/` folder, and parses **that tag's** `readme.txt` — never `trunk/readme.txt` — for
   Description/FAQ/Changelog/Screenshots. Editing `trunk/readme.txt` alone changes nothing visible
   as long as the currently-pointed-to tag already exists.
3. Screenshot **images** are read from the SVN repo's top-level `assets/` folder (sibling to
   `trunk/`/`tags/`) independent of any tag — pushing `screenshot-N.png` there takes effect
   immediately, no version bump or tag needed.
4. Screenshot **captions** come only from the numbered list under `== Screenshots ==` in whichever
   tag's `readme.txt` is currently being read (see #2). The importer pairs caption line *N* with
   file `screenshot-N.*` purely by number. **Pushing image files alone, without that tag's
   readme.txt having the matching section, produces no visible gallery at all** — not a
   gallery-without-captions, nothing.
5. Consequence: to change captions (not just images) without cutting a whole new release, the only
   options are (a) wait for the next real tag, or (b) edit the already-published tag's `readme.txt`
   directly (works, since SVN doesn't enforce tag immutability, but deviates from the convention
   that tags are immutable snapshots — treat as a last resort, not a habit).

---

## Local staging

`hooks/prepare-svn-release.sh` builds the local `trunk/`+`assets/` staging folder from the
already-built `dist/ozulabs-turbo-search-for-woocommerce-X.Y.Z.zip` (run `./build.sh "message"
[patch|minor|major]` first — it commits and builds the zip in one step). It only touches local
files — no `svn` calls, no credentials — and self-checks that `Stable tag`/`Version` agree and the
main file sits at trunk root before printing the staging path.

```bash
hooks/prepare-svn-release.sh
# => Staged at: dist/svn-release-staging
```

Output layout:
```
dist/svn-release-staging/
├── trunk/     ← unzipped from the exact dist/ build (main file directly at trunk root)
└── assets/    ← banner-*, icon-*, screenshot-* copied from this repo's root
                 (this repo keeps marketing assets loose at the repo root, not in a subfolder
                 called assets/ — that name is already used here for the plugin's own runtime
                 js/css/images shipped inside trunk)
```

---

## Running the actual SVN commands — hand them to the human, don't run them yourself

**Do not attempt to execute `svn commit`/`svn add` yourself.** Beyond the general principle of not
executing hard-to-reverse, publicly-visible actions without explicit per-run confirmation, there's
a concrete blocker: SVN auth needs the human's WordPress.org SVN password (separate from their
`.org` account password — set at profile → Account & Security → SVN password), which must never be
typed into this chat or a command constructed by the agent.

### First-time checkout (once per machine)

```bash
svn co https://plugins.svn.wordpress.org/ozulabs-turbo-search-for-woocommerce ~/ozulabs-turbo-search-svn
```

### Every release after that

```bash
cd ~/ozulabs-turbo-search-svn
svn up

STAGE=/home/edub/work/ozulabs/wp_search/free/dist/svn-release-staging   # from prepare-svn-release.sh's output

# Sync trunk with the new build (removes files the new build no longer has)
rsync -a --delete "$STAGE/trunk/" trunk/
svn add --force trunk/* -q
svn status trunk | grep '^!' | awk '{print $2}' | xargs -r svn rm

# New/changed marketing assets (banner/icon rarely change; screenshots do)
cp "$STAGE"/assets/*.png assets/
svn add assets/*.png 2>/dev/null || true   # errors harmlessly on files already under version control

svn ci -m "Version X.Y.Z - <one-line summary of what changed>" --username fearofbug

svn cp trunk tags/X.Y.Z
svn ci -m "tagging version X.Y.Z" --username fearofbug

# Verify before considering it done
svn status
ls tags/X.Y.Z/
```

### Gotchas actually hit running this on the sibling OzuPay plugin (apply here too)

- **Wrong username by default.** `svn` defaults to the local system username, not the
  WordPress.org one. Always pass `--username fearofbug` explicitly on every `svn ci`, or it
  prompts against the wrong account and fails.
- **Never delete your own shell's current directory.** `rm -rf ~/ozulabs-turbo-search-svn` while
  the shell's `cwd` is *inside* that directory breaks `getcwd()` for every subsequent command
  (`svn: E125001: Couldn't determine absolute path of '.'`). `cd` somewhere stable first if a
  checkout ever needs to be nuked and redone.
- **`svn cp trunk tags/X.Y.Z` is not idempotent if the target already exists.** If `tags/X.Y.Z/`
  is already a real, committed directory (e.g. from an earlier partial run that actually
  succeeded), running the copy again nests a whole extra `trunk/` subfolder *inside* it
  (`tags/X.Y.Z/trunk/...`) instead of erroring — same semantics as Unix `cp -r src existing-dir/`.
  **Always check `ls tags/X.Y.Z/` before the final commit** — it should contain only the plugin's
  own files (`turbo-search-for-woocommerce.php`, `readme.txt`, `includes/`, etc.), never a nested
  `trunk/`. If it's already wrong, `svn rm tags/X.Y.Z/trunk` and commit the fix before moving on.
- **Multi-line pasted commands can get fed to an unrelated interactive prompt.** If an earlier
  line in a pasted block triggers a password prompt (e.g. `svn ci` without `--username`), whatever
  is pasted afterward can be silently consumed as that prompt's input or queued and executed the
  moment it resolves — not obviously connected to what was intended. Prefer running one command at
  a time when auth is involved, or make sure every `svn ci` in a block already has `--username`
  set so nothing pauses.

---

## After the push

The importer/CDN sync isn't instant — allow a delay (minutes to hours) before checking
`wordpress.org/plugins/ozulabs-turbo-search-for-woocommerce` for the update to show. Search-index
and profile updates can lag up to 72 hours per the approval email.
