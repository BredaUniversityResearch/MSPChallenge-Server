# Config tools

The tools that split, strip, merge, normalize, verify, validate and list session configs live in their own repository,
[MSPChallenge-Config-Tools](https://github.com/BredaUniversityResearch/MSPChallenge-Config-Tools). The server uses
them as the Composer package `msp-challenge/config-tools` (namespace `MspChallenge\ConfigTools`).

- The commands are the same as before: `php bin/console app:config:list|validate|merge|merge-all|normalize|verify|strip|split`.
  Reference: `docs/config-tools-cli.md` in the package repository.
- The services (`ConfigLoader`, `SessionConfigValidator`, `PendingConfigUploads`, `ConfigUploads`) and the commands are
  registered in `config-symfony*/services.yaml`.
- The package is required as `dev-main` in `composer-symfony7.4.json` and `composer-symfony8.x.json`, and locked in the
  lock files. Update it with `composer update msp-challenge/config-tools` (for each Symfony version).
- The tests of the tools, and how the config rules work, are in the package repository. `ShippedConfigsTest` stays
  here: it checks that the configs in `ServerManager/configfiles` still give their originals.
- Releases of the phar and the executables (for the moderators) are made in the package repository
  (`config-tools-v<version>`), no longer here.
