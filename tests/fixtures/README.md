# Тестовые данные SmoothLingua

Входы для тестов из `tests/`. Для PHPUnit и Behat задайте `SMOOTHLINGUA_TEST_DATA_ROOT` абсолютным путём к этому каталогу. Из корня Moodle запускайте:

```sh
export SMOOTHLINGUA_TEST_DATA_ROOT=/absolute/path/to/smoothlingua/tests/fixtures
export SMOOTHLINGUA_TEST_PRODUCTION_ROOT=/absolute/path/to/lesson-archives
php vendor/bin/phpunit --testsuite mod_smoothlingua_testsuite
php public/admin/tool/behat/cli/run.php --tags=@mod_smoothlingua
```

Стенды PHPUnit и Behat должны быть инициализированы. Для сценария смены языка нужен официальный русский языковой пакет Moodle.

В `SMOOTHLINGUA_TEST_PRODUCTION_ROOT` хранятся оригиналы `Cambridge Empower A1 - Unit 2.zip`, `Cambridge Empower A1 - Unit 10.zip` и `Test unit.zip`. Эти ZIP хранятся отдельно от Git. Production-сценарии проверяют контрольные суммы оригиналов.

Часть импортных входов намеренно содержит синтаксические или семантические ошибки, двоичные данные и пустые файлы. Git сохраняет их байты без преобразования окончаний строк. Moodle генерирует часть вспомогательных входов непосредственно при запуске сценариев.

Входы восстановлены по историческим версиям тестов, действующим сценариям и их утверждениям. Значения из старых PHP-массивов заново записаны в JSON. Источники и известные пробелы описаны в `RECOVERY.md`.
