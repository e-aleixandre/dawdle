# Install Dawdle

Install the development dependency from Packagist **where your tests run**, using Composer 2:

```sh
composer require --dev dawdle/dawdle
```

If your tests run in Docker, run it inside that container; for Laravel Sail, see [below](#laravel-sail). See [supported versions](compatibility.md) for PHP, Linux and Apple Silicon.

## Build tools

On the first profiling run, Dawdle compiles [its small C module](../ext/) locally and checks that PHP can load it. The private cache is `$XDG_CACHE_HOME/dawdle` if set, otherwise `~/.cache/dawdle` on Linux or `~/Library/Caches/dawdle` on macOS. No permanent PHP configuration or precompiled module downloads.

Profiling requires `cc` and `php-config` matching the CLI. If they're missing:

| Test environment | Toolchain |
| --- | --- |
| Debian / Ubuntu with distro PHP (x86-64 or ARM64) | The command below, which takes the version of your `php`. |
| Official `php:*-cli` image (Debian) | Nothing to install. |
| Official `php:*-cli-alpine` image | `apk add --no-cache $PHPIZE_DEPS` |
| Laravel Sail | Nothing to install with the PHP 8.6 image, the only one checked. See [Laravel Sail](#laravel-sail). |
| macOS Apple Silicon (native ARM64) | Install Xcode Command Line Tools (`xcode-select --install`) and Homebrew PHP (`brew install php`). Use the `php` and `php-config` from the same installation. |

On Debian or Ubuntu (leave out `sudo` if you are root, as in most containers):

```sh
sudo apt-get update
sudo apt-get install build-essential "php$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')-dev"
```

Check the build without running a test:

```sh
vendor/bin/dawdle --build
```

## Laravel Sail

```sh
./vendor/bin/sail composer require --dev dawdle/dawdle
./vendor/bin/sail bin dawdle vendor/bin/phpunit
# Or:
./vendor/bin/sail bin dawdle php artisan test
```

If an older or customized image lacks the tools, open `./vendor/bin/sail root-shell`, run the Debian commands above without `sudo`, and add them to your image to keep them across rebuilds.

Do not use `sail php vendor/bin/dawdle`: it prints a script and exits with 0, but **runs no tests**.

Sail's image enables `pcov`, so Dawdle warns on every run that it can affect timings. Turn it off for the command line while you measure, and back on when you need coverage:

```sh
./vendor/bin/sail root-shell -c 'phpdismod -s cli pcov'
./vendor/bin/sail root-shell -c 'phpenmod -s cli pcov'
```

## Troubleshooting

- Compare `php -v` and `php-config --vernum`. Set `PHP_CONFIG=/path/to/php-config` to override detection. `CC` accepts one compiler executable, not shell flags.
- On Apple Silicon, check `uname -m` and `php -r 'echo php_uname("m");'` for `arm64`. If Laravel Herd lacks matching development headers, use a Homebrew CLI compatible with your app: `vendor/bin/dawdle --php "$(brew --prefix php)/bin/php" --build`. Use the same `--php` when running tests. On Windows or Intel Macs use a Linux test container.
- Use a private, executable cache directory. If no private cache is available, Dawdle builds in a temporary directory for the run. On `noexec` mounts choose another `XDG_CACHE_HOME` or `TMPDIR`.
- For a manual build, copy `ext/` and run `phpize && ./configure --enable-dawdle && make`. Set `DAWDLE_SO=/absolute/path/to/modules/dawdle.so` only for a trusted module built for this PHP ABI. No `make install` is needed. This is a Composer library, not a PIE package or PHAR.
- To uninstall, remove the development dependency, then optionally delete Dawdle's cache directory.
