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
