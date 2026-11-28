# Releasing

Plugins only get a new version of the library when it is tagged and they update to it.
A push alone changes nothing for them.

1. Pick the version (semver):
   - `0.1.0` to `0.1.1`: bug fix.
   - `0.1.0` to `0.2.0`: new feature, nothing that plugins use changes.
   - `1.x` to `2.0.0`: something plugins rely on changed (see "Compatibility" in
     DECISIONS.md). Avoid.
2. Put it in `load.php`: `$GLOBALS['dotcamp_library_client_copies']['X.Y.Z'] = __DIR__;`.
   This number decides which copy wins on a site, so it must match the tag.
3. Commit, wait for CI to pass, then tag and push:

   ```bash
   git tag vX.Y.Z
   git push origin vX.Y.Z
   ```

4. In each plugin: `composer update dotcamp/library-client`, test, and commit
   `composer.lock`.
