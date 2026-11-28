# Decisions

## Why a shared package (2026-11-28)

Tableberg had its own pattern library client. Ultimate Blocks and the other DotCamp
plugins need the same one. Copying it into each plugin meant every fix in five places,
copies drifting apart, and on a site with several DotCamp plugins one "Library" button
and one modal per plugin. So the client lives in this one repository and every plugin
ships it as a Composer package.

Rejected:

- A separate "DotCamp Library" plugin the user installs: one more thing to install, and
  wordpress.org discourages plugins that need another plugin.
- A copy per plugin with only the button de-duplicated in JavaScript: one button, but
  still five copies of the code.

## Newest copy wins (load.php)

Each plugin ships its own copy, in its own version. Every copy registers itself
(`$GLOBALS['dotcamp_library_client_copies'][version] = folder`) and on `plugins_loaded`
(priority 1) the newest one is loaded, once. Freemius and Action Scheduler use the same
idea.

- Versions are compared with `version_compare()`, so `0.10.0` is newer than `0.9.0`.
- The function that picks the copy (`dotcamp_library_client_load`) is defined by whichever
  copy loads first, so an old copy's version of it may run. It must never change.
- Not loaded through Composer's `files` autoload: Composer runs a `files` entry once per
  package name across all plugins on the site (`$GLOBALS['__composer_autoload_files']`),
  so a second plugin's copy would never register. Plugins `require_once` `load.php`.
- The classes are autoloaded from the winning copy's `src/` only. The package declares no
  PSR-4 autoload, so no plugin's Composer autoloader can load a class from an older copy.

## Compatibility

The newest copy serves plugins built against older copies. So the contract with plugins,
the `dotcamp_library_register` action and the fields of `register_product()`, only grows:
fields may be added (with a default), never removed or changed in meaning. A change that
breaks it is a new major version and must still accept the old registration.

## PHP 7.0

Tableberg supports PHP 7.0 and Ultimate Blocks PHP 7.2, and the library runs inside both.
So no arrow functions, typed properties, nullable types or other syntax newer than 7.0.
CI checks the syntax on every version from 7.0 to 8.5.

## Products register through an action

`add_action( 'dotcamp_library_register', ... )` instead of calling a function: the plugin
does not need to know which copy won or whether it is loaded yet. `pro_active` and
`license_key` are callables, asked only when needed, because a pro add-on may load after
its free plugin registered.

## Public repository (2026-11-28, user's call)

The code only fetches and shows patterns and ships inside free plugins on wordpress.org
anyway, so there is nothing to hide. Public also means Composer needs no GitHub token.

## Editor script (js/, built to build/)

- Plain JavaScript (JSX), not TypeScript. Tableberg's TypeScript needed its own typings
  for `@wordpress/*` packages and a tsconfig; for this small script that setup costs more
  than it gives. The server plugin's editor script is plain JavaScript too.
- `build/` is committed: plugins get the package through Composer, which does not run
  npm. CI builds again and fails if the result differs from the committed `build/`.
  Node 20 (`.nvmrc`), the same in CI, so both builds match.
- One `@wordpress/data` store, `dotcamp/library` (`isOpen`, `product`, `replaceClientId`).
  The header button, the modal and plugins all go through it, so a plugin's block
  placeholder opens the same modal as the header button:
  `window.dotcampLibrary.open( { product: 'tableberg', replaceClientId } )`.
- One header button and one modal for all products. With several products the modal has
  a tab per product and the button says "DotCamp Library"; with one it says
  "Tableberg Library" and shows the product's `icon_url`.
- Product texts ("Update Tableberg to use this pattern", the upgrade link) come from the
  registration (`label`, `upgrade_url`), so nothing in the script names a product.
- No `@wordpress/icons`: it would be bundled, and its React peer version clashes with
  `@wordpress/scripts` 35. The two icons are drawn with `@wordpress/primitives`, which
  WordPress already loads.
- The script is only enqueued when every script it depends on is registered.
  `react-jsx-runtime` came with WordPress 6.6, so on older WordPress there is no library
  button instead of a broken editor. Tableberg's own build already needs 6.6.
- Text domain `dotcamp-library`. How its translations reach sites (each plugin ships its
  own .mo files, or a language pack) is not decided yet.

## What a plugin gets (.gitattributes)

Plugins only need `load.php`, `src/` and `build/`. `.gitattributes` marks everything else
`export-ignore`, so it is left out of the package Composer installs: GitHub's zip downloads
honour it, and so does Composer's path-repository mirror (without it, a local path install
copied `node_modules`, 555 MB; with it, 84 KB).

## Where plugins get it (2026-11-28)

GitHub: https://github.com/DotCamp/dotcamp-pattern-library-client (public). Plugins add it
as a Composer `vcs` repository and require `dotcamp/library-client` (`^1.0`); the package
name comes from composer.json, not from the repository name. Composer downloads the tag's
zip from GitHub, which leaves out the `export-ignore` files.

Before the repository existed, Tableberg used a `path` repository pointing at the local
folder, with `symlink: false`. Copy, not symlink: PHP resolves `__DIR__` through a symlink
to the real folder outside `wp-content/plugins`, and then `plugins_url()` cannot build the
script's URL. Worth remembering when trying an unreleased version in a plugin.

## Images are copied on insert (Media_Importer, 2026-11-28)

A pattern's images live on the library site. Inserted as they are, the post would load them
from blockslibrary.com forever, and an id such as `"imgID":323` names an attachment of the
library site, which on the user's site is another image or none. So on insert:

- The editor calls `POST /dotcamp-library/v1/{product}/import` `{ slug }` instead of
  inserting the markup it already has. The route sanitizes the pattern, then
  `Media_Importer` copies its images and returns the new markup. This runs on the user's
  site (the library package), not on the library server: only the user's site can add to
  its own media library. The server needs no change.
- Only image URLs (jpg, png, gif, webp, avif) on the library's host are copied, the host
  from `DOTCAMP_LIBRARY_URL` (filter `dotcamp_library_media_hosts` for a CDN). Download with
  `download_url()`, add with `media_handle_sideload()`, which checks the real file type.
  At most 30 images per pattern, 30 seconds each.
- Reuse: each copy keeps the URL it came from in attachment meta `_dotcamp_library_source`.
  Inserting the same pattern again reuses the copies instead of filling the media library.
- URLs are replaced in every attribute string and in the HTML. Ids follow two rules,
  because blocks store them differently:
  1. In an attribute object that holds a copied URL as its whole value, sibling integer
     keys named `id`, `*Id` or `*ID` get the copy's id (`{imgURL, imgID}`, `{url, id}`).
  2. A block with an integer `id` attribute whose HTML shows exactly one copied image and a
     `wp-image-{id}` class (core/image keeps its URL only in the HTML) gets the copy's id.
  Then `wp-image-{old}` classes become `wp-image-{new}`, so core/image stays valid.
- An image that cannot be copied keeps its library URL; the insert never fails because of
  an image. If the import request itself fails, the editor inserts the markup it loaded.
  Users without `upload_files` get the pattern unchanged.
- The editor shows "Adding images…" on the card while it runs, and the snackbar says how
  many images were added.
