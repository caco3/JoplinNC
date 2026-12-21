# Publishing on the Nextcloud App Store

Steps from the [App Store developer guide](https://nextcloudappstore.readthedocs.io/en/latest/developer.html).
Steps 1–3 are done once by the maintainer. A pushed tag creates the GitHub release; publishing it on the App Store is a
separate, manual step (4).

## Already in place

- `appinfo/info.xml` validates against the [App Store schema](https://apps.nextcloud.com/schema/apps/info.xsd) (checked in CI): SPDX licence `AGPL-3.0-or-later`, author, category, bug tracker, website, screenshots (HTTPS, under 2 MiB), Nextcloud 33–35, PHP 8.2+.
- `CHANGELOG.md` in Keep a Changelog format; the App Store imports the `## <version>` entry of each release.
- `SECURITY.md` for private vulnerability reports.
- Release archive `joplinnc-<version>+0-<hash>.tar.gz` with a single top-level folder `joplinnc/` (`tools/package.sh`), no `.git`, `node_modules`, sources or tests.
- Uninstall cleanup (repair step `OCA\JoplinNC\Migration\Uninstall`), as the App Store rules require.
- The name does not contain "Nextcloud" (App Store rule).

## 1. Certificate (once)

```sh
mkdir -p ~/.nextcloud/certificates && cd ~/.nextcloud/certificates
openssl req -nodes -newkey rsa:4096 -keyout joplinnc.key -out joplinnc.csr -subj "/CN=joplinnc"
```

Keep `joplinnc.key` secret. Submit `joplinnc.csr` at https://apps.nextcloud.com/developer/apps/submit (App ID `joplinnc`,
repository https://github.com/caco3/JoplinNC). This opens a pull request on
[nextcloud/app-certificate-requests](https://github.com/nextcloud/app-certificate-requests). After it is merged, save the
signed certificate as `~/.nextcloud/certificates/joplinnc.crt`.

## 2. Register the app (once)

```sh
echo -n "joplinnc" | openssl dgst -sha512 -sign ~/.nextcloud/certificates/joplinnc.key | openssl base64
```

Paste the certificate and this signature at https://apps.nextcloud.com/developer/apps/new.

## 3. Repository secrets (once)

In GitHub → Settings → Secrets and variables → Actions:

- `APP_PRIVATE_KEY`: the content of `joplinnc.key`
- `APPSTORE_TOKEN`: the API token from https://apps.nextcloud.com/account/token

## 4. Each release

Before changing the texts in `appinfo/info.xml`: `tools/preview-appinfo.py --open` shows the name, summary and description
(English and German) as a page, a rough imitation of the store listing. The store checks `info.xml` only when a release is
uploaded, and takes the listing from it.

1. Add a `## <version> – <date>` section to `CHANGELOG.md` and commit. The version is not set anywhere else:
   `tools/version.sh` takes it from the tag and `tools/package.sh` writes it into the packed `info.xml`.
2. `git tag -a v<version> -m "JoplinNC <version>" && git push origin v<version>`: the Release workflow runs the
   tests, builds the archive, validates its `info.xml` and creates the GitHub release with the changelog entry.
3. App Store, by hand: GitHub → Actions → **App Store** → Run workflow with the tag. It signs the release archive
   and uploads it, after checking that the `info.xml` inside has the tag's version. Without the workflow: download the
   archive of the GitHub release (`gh release download v<version> -p 'joplinnc-*.tar.gz'`; a local build has other
   bytes), `openssl dgst -sha512 -sign ~/.nextcloud/certificates/joplinnc.key joplinnc-<version>.tar.gz | openssl base64 -A`,
   then enter the GitHub release download link and the signature at https://apps.nextcloud.com/developer/apps/releases/new.
   (Releases up to 0.20.0 were named `joplinnc-<version>+0-<hash>.tar.gz`.)
