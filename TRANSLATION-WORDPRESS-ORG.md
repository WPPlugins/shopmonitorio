# WordPress.org German Translation - Submission Guide

This guide covers importing German translations for the ShopMonitor.io plugin on [translate.wordpress.org](https://translate.wordpress.org/projects/wp-plugins/shopmonitorio/).

## Files

| File | GlotPress project | Purpose |
|------|-------------------|---------|
| [`languages/shopmonitorio-stable-readme-de_DE.po`](languages/shopmonitorio-stable-readme-de_DE.po) | **Stable Readme** | Public plugin page (description, FAQ, installation, changelog) |
| [`languages/shopmonitorio-de_DE.po`](languages/shopmonitorio-de_DE.po) | **Stable** | Plugin UI strings (wp-admin, REST API messages) |

Locale: `de_DE` (informal „du“-Form, WordPress German convention).

---

## Step 1: Log in

1. Open [login.wordpress.org](https://login.wordpress.org/)
2. Sign in as **winningsolutions** (plugin author account)

---

## Step 2: Import Stable Readme translations (plugin page)

1. Open the import page:
   **https://translate.wordpress.org/projects/wp-plugins/shopmonitorio/stable-readme/de/default/import-translations/**
2. Click **Choose File** and select:
   `wordpress-plugin/shopmonitorio/languages/shopmonitorio-stable-readme-de_DE.po`
3. Leave status as **Waiting** (default for non-PTE users)
4. Click **Import**
5. Verify on the translation list:
   **https://translate.wordpress.org/projects/wp-plugins/shopmonitorio/stable-readme/de/default/**
   - all ~59 strings should show as **Waiting** (yellow)

---

## Step 3: Import Stable translations (plugin UI)

1. Open the import page:
   **https://translate.wordpress.org/projects/wp-plugins/shopmonitorio/stable/de/default/import-translations/**
2. Upload:
   `wordpress-plugin/shopmonitorio/languages/shopmonitorio-de_DE.po`
3. Click **Import**
4. Verify:
   **https://translate.wordpress.org/projects/wp-plugins/shopmonitorio/stable/de/default/**

---

## Step 4: Request PTE status (one-time)

Without **Project Translation Editor (PTE)** rights, imported strings stay in **Waiting** and do not appear on the public plugin page until a GTE or PTE approves them.

### Post on Make WordPress Polyglots

1. Go to **https://make.wordpress.org/polyglots/**
2. Click **+ New Post**
3. Use the title and body below (adjust if needed)

**Title:**

```
PTE Request for ShopMonitor.io
```

**Body:**

```
I am the plugin author of https://wordpress.org/plugins/shopmonitorio/.

I have added German translations for the plugin readme and UI strings and imported them into GlotPress. Please add the following WordPress.org user as Project Translation Editor:

- https://wordpress.org/plugins/shopmonitorio/

o #de_DE - @winningsolutions
o #de_DE_formal - @winningsolutions

If you have any questions, just comment here. Thank you!
```

4. Publish the post and wait for a German GTE to grant PTE (usually within a few days)

Reference: [PTE Request handbook](https://make.wordpress.org/polyglots/handbook/plugin-theme-authors-guide/pte-request/)

---

## Step 5: Approve translations (after PTE is granted)

Once PTE is assigned:

### Stable Readme

1. Open **https://translate.wordpress.org/projects/wp-plugins/shopmonitorio/stable-readme/de/default/?filters[status]=waiting**
2. For each **Waiting** string (or use bulk actions if available):
   - Open the string
   - Click **Approve** (sets status to **Current**)

### Stable (UI strings)

1. Open **https://translate.wordpress.org/projects/wp-plugins/shopmonitorio/stable/de/default/?filters[status]=waiting**
2. Approve all **Waiting** entries

Alternatively, re-import the same `.po` files with status **Current** (PTE-only option on the import screen).

---

## Step 6: Verify on wordpress.org

After approval and language pack generation (can take several hours):

1. Open **https://de.wordpress.org/plugins/shopmonitorio/**
2. Confirm description, FAQ, and installation sections are in German
3. Optional: install the plugin on a German (`de_DE`) test site and confirm wp-admin strings load from the language pack

---

## Optional: German (Formal) - `de_DE_formal`

After `de_DE` is complete, duplicate translations with „Sie“ instead of „du“ for:

**https://translate.wordpress.org/projects/wp-plugins/shopmonitorio/stable-readme/de-formal/default/import-translations/**

Lower priority - most German WordPress sites use `de_DE`.

---

## Troubleshooting

| Issue | Action |
|-------|--------|
| Import shows 0 new strings | `msgid` must match GlotPress originals exactly (spacing, em dashes, line breaks) |
| Strings stay Waiting | PTE not granted yet - follow Step 4 |
| Plugin page still English | Readme translations need **Stable Readme** project, not **Stable** |
| UI still English | **Stable** project + language pack must reach 90%+ for auto-update |

---

## Updating translations after readme changes

1. Edit [`readme.txt`](readme.txt) and commit to SVN trunk
2. Wait for GlotPress to sync new/changed strings (usually within 24 h)
3. Translate new strings on GlotPress or update `shopmonitorio-stable-readme-de_DE.po` and re-import
