# Sources of the runtime

`runtime/php` in the standalone archives of agent-loop is a static PHP. Two libraries in it are under the GNU Lesser
General Public License, version 2.1: libiconv, and libmbfl, which is in PHP's source at `ext/mbstring/libmbfl`. This
archive has the sources of both, unchanged, as the build downloaded them.

How it was built is in `standalone-release.yml` beside this file: the version and the checksums of
[static-php-cli](https://github.com/crazywhalecc/static-php-cli), the list of extensions, and the commands. To build it
with sources you changed, give them to static-php-cli:

```bash
./spc download --with-php=<version> --for-extensions="<list>" --prefer-pre-built \
  --custom-local=libiconv:/path/to/libiconv --custom-local=php-src:/path/to/php-src
./spc build "<list>" --build-cli
```

Then replace `runtime/php` of an unpacked archive with `buildroot/bin/php`. `agent-loop.phar` is not linked with it
and runs on any PHP that has the extensions of the list.
