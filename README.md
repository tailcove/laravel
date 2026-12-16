<a href="https://tailcove.dev/docs/sending-logs/laravel-package"><picture><source media="(prefers-color-scheme: dark)" srcset="https://raw.githubusercontent.com/tailcove/.github/main/profile/assets/packages/laravel-dark.svg"><source media="(prefers-color-scheme: light)" srcset="https://raw.githubusercontent.com/tailcove/.github/main/profile/assets/packages/laravel-light.svg"><img alt="tailcove/laravel: Tailcove for Laravel. Version, runtime support, size and license." src="https://raw.githubusercontent.com/tailcove/.github/main/profile/assets/packages/laravel-dark.svg" width="100%"></picture></a>

## Introduction

`tailcove/laravel` sends your Laravel app's logs to Tailcove, where you can search them, follow them live and get alerts on them. It adds a `tailcove` log channel that batches lines and sends them after the response, so logging never slows a request, and it masks passwords and tokens before anything leaves your server. Run `php artisan tailcove:install` after installing and it connects the app in your browser.

## Installation

```bash
composer require tailcove/laravel
```

Requires PHP 8.1+ and Laravel 10, 11, 12 or 13.

## Official documentation

Setup, options and examples for Tailcove for Laravel are in the [Tailcove documentation](https://tailcove.dev/docs/sending-logs/laravel-package).

## Contributing

Thank you for considering contributing to Tailcove for Laravel! Please read the [contribution guide](https://github.com/tailcove/.github/blob/main/CONTRIBUTING.md) before you open a pull request.

## Code of conduct

To keep the Tailcove community welcoming to everyone, please review and follow the [Code of Conduct](https://github.com/tailcove/.github/blob/main/CODE_OF_CONDUCT.md).

## Security vulnerabilities

Please review [our security policy](https://github.com/tailcove/.github/blob/main/SECURITY.md) on how to report a security vulnerability. Don't open a public issue for one.

## License

Tailcove for Laravel is open-source software licensed under the [MIT license](https://github.com/tailcove/laravel/blob/main/LICENSE).
