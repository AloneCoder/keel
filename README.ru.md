# ![Keel](.github/keel-banner.webp)

**Keel — микрофреймворк для API и веб-приложений на PHP 8.4+.** Одни и те же контроллеры
работают под PHP-FPM и в долгоживущих воркерах FrankenPHP или RoadRunner.

[Документация](https://alonecoder.github.io/keel/ru/) · [Изменения](CHANGELOG.md) · [English](README.md)

## Быстрый старт

Создайте приложение командой `composer create-project keel/skeleton my-app`, затем запустите локальный сервер.

```bash
cd my-app
composer serve
```

Откройте `http://127.0.0.1:8080/` — в ответ придёт `{"hello":"keel"}`. В [контроллере стартового проекта](https://github.com/AloneCoder/keel-skeleton/blob/v1.2.0/src/Controller/HomeController.php) также есть примеры рендеринга страницы на Twig и валидации JSON-запроса.

## Документация

Keel использует HTTP-сообщения PSR-7, middleware PSR-15 и PHP-атрибуты для маршрутизации.
При подготовке к деплою можно скомпилировать контейнер сервисов и закэшировать маршруты.

- **Ядро** · [Контейнер](docs/ru/container.md) · [Маршрутизация](docs/ru/routing.md) · [HTTP и ядро](docs/ru/http.md)
- **Приложение** · [Конфигурация, обнаружение классов и консоль](docs/ru/app.md) · [Среды выполнения](docs/ru/runtime.md) · [Тестирование](docs/ru/testing.md)
- **API** · [Сессии и подписанные cookie](docs/ru/session.md) · [Аутентификация и лимиты запросов](docs/ru/auth.md) · [OpenAPI](docs/ru/openapi.md) · [Проверки состояния и метрики](docs/ru/observability.md)
- **Интеграции** · [База данных](docs/ru/database.md) · [Шаблоны](docs/ru/views.md) · [Кэш](docs/ru/cache.md) · [HTTP-клиент](docs/ru/http-client.md) · [Файловое хранилище](docs/ru/storage.md) · [Локализация](docs/ru/i18n.md) · [Почта](docs/ru/mail.md)

Keel следует семантическому версионированию. Гарантии совместимости описаны в [политике стабильности API](docs/ru/api.md).

## Запуск примера из репозитория

В корне репозитория установите зависимости и запустите сервер.

```bash
composer install
php -S 127.0.0.1:8080 -t examples/hello/public examples/hello/public/index.php
```

Во втором терминале запросите страницу и выведите список маршрутов.

```bash
curl http://127.0.0.1:8080/hello/world
php examples/hello/bin/console keel:routes
```

В консоли есть `keel:routes`, `keel:compile`, `keel:cache-clear`, `keel:debug:container`, `keel:doctor`,
`keel:preload`, `keel:openapi`, `keel:serve` (встроенный сервер или worker mode FrankenPHP с
`--watch`), `keel:install` (пакет, провайдер, middleware и конфиг компонента за один шаг),
`keel:ai:init` (`AGENTS.md` и `llms.txt`) и генераторы `keel:make:*` для контроллеров, команд,
middleware, слушателей, проверок здоровья, аутентификаторов и политик; см.
[Приложение](docs/ru/app.md).

## Разработка

```bash
composer install
composer test
composer stan
composer cs
composer infection
```

CI запускает тесты на PHP 8.4 и 8.5, PHPStan на уровне max, php-cs-fixer и Infection для
контейнера, роутера, аутентификации, лимитов, здоровья и метрик (порог MSI 80%).

## Пакеты

`keel/framework` — всё целиком. Четыре компонента публикуются и отдельно, как read-only срезы этого
репозитория, которые фреймворк `replace`-ит: [keel/container](https://github.com/AloneCoder/keel-container),
[keel/router](https://github.com/AloneCoder/keel-router), [keel/http](https://github.com/AloneCoder/keel-http)
(зависит от router и validation) и [keel/validation](https://github.com/AloneCoder/keel-validation).
Issue и pull request — сюда; `bin/split vX.Y.Z` пушит срезы.

## Бенчмарки

In-process, один маршрут (`GET /json/42`, JSON-тело), prod-режим с прогретыми кэшами,
PHP 8.4.21 с opcache, JIT выключен, ноутбук на Apple Silicon, 30 000 итераций после прогрева.
Цифра показывает накладные расходы фреймворка на запрос; SAPI и сеть исключены.
Воспроизвести: `cd benchmarks && composer install && php -d opcache.enable_cli=1 run.php`.

| Фреймворк | старт (мс) | мкс / запрос | запросов / с | память после старта |
|---|---|---|---|---|
| Keel 0.1.0 (скомпилированный контейнер, кэш роутов) | 11,8 | 4,8 | 208 000 | 0,21 МБ |
| Slim 4.15 (маршруты-замыкания, без контейнера) | 5,9 | 4,8 | 206 000 | 0,07 МБ |
| Symfony 8.1 MicroKernel (FrameworkBundle, `#[Route]`) | 29,5 | 31,0 | 32 000 | 0,52 МБ |

Память: prod-старт загружает 30 файлов (26 классов, 3 файла кэшей, 1 файл конфига), около
0,3 МБ кучи без opcache и заметно меньше 100 КБ с ним; объекты `Route` создаются только для
совпавших маршрутов, а после запроса не остаётся ничего: 2000 запросов подряд добавляют 0 байт.
`keel:preload` генерирует скрипт для `opcache.preload`, чтобы php-fpm линковал классы один раз: с ним
старт выделяет 4 КБ и загружает 3 файла, а старт плюс первый запрос падает с 12,8 до 2,7 мс.
Измерить: `php -d opcache.enable_cli=1 memory.php` и `memory-classes.php` в `benchmarks/`.

Под реальным сервером: FrankenPHP 1.12 worker mode (8 воркеров), `oha` с 64 соединениями 10 с на том
же ноутбуке, тот же JSON-маршрут: Keel 8 486 запросов/с, Slim 8 603 запросов/с, медиана 5,2 мс и
p99 34 мс у обоих, все ответы 200. Воспроизвести: `benchmarks/frankenphp/run.sh`.

Keel в этой таблице делает на запрос больше, чем приложение на Slim (контроллер с
атрибутами, разрешение аргументов с приведением типов, обработчик Problem Details,
middleware из контейнера) за ту же цену. У Symfony в цифру входит полный цикл событий
HttpKernel и `terminate()`.

## Дорожная карта

### Что дальше

Приоритеты следующего релиза определит обратная связь от проектов, которые используют Keel. Очереди и планировщики остаются за рамками фреймворка.

### Выпущенные версии

- **[1.7.0](CHANGELOG.md#170---2026-11-05) · Обработка запросов.** Ограничили затраты на разбор больших JSON-объектов и исправили идемпотентность повторных запросов для cookie-сессий и multipart-форм.

- **[1.6.0](CHANGELOG.md#160---2026-11-04) · Доступ и маршрутизация.** Правила доступа класса и метода теперь действуют одновременно. Ограничения маршрута проверяют и декодированные значения параметров.

- **[1.5.1](CHANGELOG.md#151---2026-10-29) · Безопасность.** Изолировали кэшированные ответы и ключи идемпотентности разных клиентов, усилили проверку размера тела запроса.

- **[1.5.0](CHANGELOG.md#150---2026-10-22) · Исходящие запросы и почта.** Добавили повторные HTTP-запросы с circuit breaker, подписанные URL и интеграцию с Symfony Mailer.

- **[1.4.0](CHANGELOG.md#140---2026-10-22) · HTTP и воркеры.** Появились ключи идемпотентности, аутентификация JWT/JWKS, Server-Sent Events и выполнение задач после отправки ответа.

- **[1.3.0](CHANGELOG.md#130---2026-10-22) · Маршрутизация и сервисы приложения.** Появились группы маршрутов, защита от CSRF, политики доступа, поддержка Redis и Memcached и команда диагностики `keel:doctor`.

- **[1.2.1](CHANGELOG.md#121---2026-10-21) · Инструменты разработки.** Добавили генераторы проверок состояния и аутентификаторов, расширили мутационное тестирование.

- **[1.2.0](CHANGELOG.md#120---2026-10-21) · Интеграции.** Подключили PDO и Doctrine DBAL с проверками состояния, Twig и Latte, кэш PSR-16 без зависимостей и HTTP-клиент PSR-18 на базе cURL.

- **[1.1.0](CHANGELOG.md#110---2026-10-21) · API в продакшене.** Добавили аутентификацию, лимиты запросов, проверки состояния, метрики Prometheus и генерацию OpenAPI 3.1. Команда `keel:serve` позволила локально запускать воркеры FrankenPHP.

- **[1.0.0](CHANGELOG.md#100---2026-10-21) · Стабильный API.** Зафиксировали [публичный API и гарантии совместимости](docs/ru/api.md).

## Лицензия

[MIT](LICENSE).
