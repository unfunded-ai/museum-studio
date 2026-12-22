# Museum.Studio

**→ [unfunded.ai/museum-studio](https://unfunded.ai/museum-studio/)** · pictures, the five website designs and the setup guide, step by step

A collector asks about a painting you sent to a gallery last spring. Is it still there? What price did you give them? Where is the photograph? Museum.Studio keeps those details with the painting, and the same record puts it on your website, in a private selection for a collector and on the invoice when it sells.

Free studio software for artists. One calm place for your artwork records, images, prices, collectors, sales, paperwork, lookbooks and your own website.

You run it yourself, on your own web hosting. Your records stay with you. No plans, no fees, no commission.

Free for artists to show and sell their own work. See [LICENSE](LICENSE).

## What you need

- **Web hosting with PHP 8.3 or newer and a MySQL or MariaDB database.** Ordinary paid shared hosting is fine, from about $5 a month. Free web hosts are not recommended: they block email and other things the app needs.
- **The usual PHP building blocks,** which normal web hosts have switched on: GD or Imagick (pictures), mbstring, intl, zip, curl, fileinfo and PDO MySQL. If a screen stays white after upload, ask your web host to switch these on.
- **A web address of your own**, for example `yourname.com`. Museum.Studio becomes the website at that address. Your private studio is at `yourname.com/studio`. It can also live in a folder, for example `yourname.com/art`. Use one copy per web address.
- **The padlock (https)** if you want to take payments. Most web hosts include it for free.

Besides your web hosting you need no account with anyone. Nothing from your studio is sent to us. When you search, your copy fetches the list of help guides from our help site and looks through it on your own web host.

## Set it up

Allow about an hour the first time.

1. **Download** [`museum-studio.zip`](https://github.com/unfunded-ai/museum-studio/raw/download/museum-studio.zip) and unzip it on your computer.
2. **Create a database.** In your web host's control panel, make a new, empty database and a database user for it. Write down three things: the database name, the user and the password.
3. **Upload.** Put everything that is inside the `website` folder into your website's folder at your web host. That folder is often called `public_html` or `htdocs`. Hidden files must come along too, above all the one named `.htaccess`. If you do not see it, switch on "show hidden files" in your file manager.
4. **Open `yourname.com/studio`** in your browser. The setup screen appears.
5. **Find your setup code.** In your web host's file manager, open the file `setup-code.php` in the folder you just uploaded. Copy the code from it. It proves the site is yours.
6. **Fill in the setup screen** and press **Create my studio**. Then sign in.

Stuck on a step? The setup screen has a ready-made question you can paste into the AI you already use, such as Claude or ChatGPT. It will walk you through your own web host, one small step at a time.

Step-by-step guide: <https://support.museum.studio/documentation/set-up-your-studio/>

## Where your things are kept

- **Your records** are in the database.
- **Your images and private files** are in a folder named `museum-studio-data`. It is created next to your website folder, not inside it, and it carries its own lock file, so nobody can open it from the web. If you install into a folder such as `yourname.com/art`, the data folder lands one level up, inside your main website folder. The lock file then keeps it shut on Apache and LiteSpeed web hosts, which is what shared hosting uses.
- **Your settings** are in one file, `app/config.local.php`, inside your website folder.

To make a backup, keep a copy of those three. That is the only complete backup. From inside the studio you can also download the main lists: Settings, then Account, gives you one spreadsheet with your works, people, sales and offers, and one zip with your artwork images.

## Getting paid

Under **Payments** you choose one of two ways:

- **PayPal.** You paste two codes from your own PayPal account. Money goes from the collector straight to you. Your site needs the padlock (https).
- **No Cards.** Collectors inquire, and you take payment yourself by bank transfer, Venmo, Zelle or however you like.

## Email

Museum.Studio sends email (password resets, messages to collectors) through your web host's own mail. There is nothing to set up. If your web host does not send mail for websites, those emails will not arrive. Ask your host, or choose a host that does.

## Optional extras

Both need a "scheduled job" (cron job) at your web host. Skip them if that means nothing to you; the app works without them.

- **Prices in a second currency.** The exchange rates come from the European Central Bank. To fetch them, let your host run `php app/refresh_reference_rates.php` in your website folder once an hour.
- **A daily locked backup.** `app/studio_backup_daily.php` makes one. The first lines of that file explain the one setting it needs.

## If your web address changes

The copy remembers the address it was set up on and uses it in emails and shared links. If you move it to another address, open `app/config.local.php` and change the line `public_origin` to the new address.

## Updating to a newer version

Download the new zip and upload the contents of its `website` folder over the old files. Your database, your `museum-studio-data` folder and your `app/config.local.php` are not part of the download, so they stay as they are. Make a backup first.

## Help

Guides for every screen: <https://support.museum.studio>

There is no support desk. Museum.Studio is given away as it is. Your own AI is a good helper for questions about your web host.

## For developers

- The app is plain PHP with MariaDB or MySQL. The web root is `public/`. The website front door is `public/index.php`, the studio is `public/studio/index.php`, shared code is in `public/app/`.
- Tests: `tools/run-tests.sh` runs every PHP test listed as `keep` in `tests/LABELS.tsv`. It needs a database; set `STUDIO_TEST_DB_HOST`, `STUDIO_TEST_DB_PORT`, `STUDIO_TEST_DB_USER` and `STUDIO_TEST_DB_PASSWORD`. Run it only on a development copy: it removes `app/config.local.php` and empties its test database.
- The website editor is built from `frontend/microsite/` with `npm install` and `npm run build`.
- The download is made with `tools/make-download.sh`.
- What comes from others (the website editor's libraries, fonts, icons, data) and its licences: [THIRD-PARTY.md](THIRD-PARTY.md), with the licence texts in `licenses/`.
- Bundled images, fonts and icons, and where they come from: [LICENSES-ASSETS.md](LICENSES-ASSETS.md).

## License

Copyright (c) 2026 unfunded.ai. [PolyForm Noncommercial License 1.0.0](LICENSE), with one added permission: artists may use Museum.Studio free of charge to show and sell their own artwork.

---

Made at [unfunded.ai](https://unfunded.ai). Real software by one person. AI writes the code: [how it is made](https://unfunded.ai/about/).
