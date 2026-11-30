# theblue.email Forms for WordPress

The WordPress plugin for [theblue.email](https://theblue.email). It adds your theblue.email signup forms to your site as a block or a shortcode, and sends newsletter signups from Gravity Forms and Contact Form 7 to theblue.email.

- **Install it** from [WordPress.org](https://wordpress.org/plugins/theblue-email-forms/), or in your site's admin under Plugins → Add New.
- **Features, FAQ, privacy and changelog:** see [`readme.txt`](readme.txt). WordPress.org builds the plugin page from that file, so it is the only full description.
- **Requires** WordPress 6.4 or later and PHP 8.1 or later.

## Support

Ask questions in the [support forum](https://wordpress.org/support/plugin/theblue-email-forms/). Report bugs there or in [GitHub issues](https://github.com/marziolek/theblue.email-wordpress-plugin/issues).

## Building

```bash
bin/build-zip.sh
```

This writes `dist/theblue-email-forms.zip`: the plugin as WordPress installs it, without the files listed in `.distignore`.

## Releasing

1. Set the new version in the plugin header, `TBEF_VERSION`, the `Stable tag` in `readme.txt` and `blocks/form/block.json`, and add a changelog entry to `readme.txt`. `php bin/check-versions.php` checks that all four agree.
2. Push a tag `v1.2.3` (the new version). The Release workflow checks the versions and creates a draft GitHub release with the zip attached.
3. Publish the draft release. The Deploy workflow then commits the release to the WordPress.org repository.

A change to only `readme.txt` or `.wordpress-org/` (icons, banners, screenshots) on `main` is sent to WordPress.org without a release.

## License

[GPL-2.0-or-later](https://www.gnu.org/licenses/gpl-2.0.html). The bundled Instrument Sans font is under the [SIL Open Font License](assets/fonts/OFL.txt).
