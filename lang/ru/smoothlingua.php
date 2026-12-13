<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Русский языковой пакет для администрирования импорта SmoothLingua.
 *
 * @package    mod_smoothlingua
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

$string['badzip'] = 'Не удалось открыть загруженный файл как ZIP-архив.';
$string['importactionbusy'] = 'Импорт сейчас занят. Повторите попытку через некоторое время.';
$string['importactionstale'] = 'Статус импорта изменился. Проверьте доступные действия.';
$string['importactorunavailable'] = 'Учётная запись инициатора импорта больше недоступна для продолжения.';
$string['importbacktolist'] = 'К списку импортов';
$string['importchoice_course'] = 'Выберите подходящий курс';
$string['importchoice_createcourse'] = 'Подтвердите создание нового курса';
$string['importchoice_root'] = 'Выберите родительский раздел курса';
$string['importchoice_scope'] = 'Выберите подходящий раздел или подраздел';
$string['importchoicestale'] = 'Варианты импорта изменились. Проверьте доступные параметры и повторите выбор.';
$string['importcleaned'] = 'Очистка завершена';
$string['importcleanup'] = 'Удалить данные импорта';
$string['importcleanupaccepted'] = 'Запущена необратимая очистка импорта.';
$string['importcleanupconfirm'] = 'Удалить без возможности восстановления';
$string['importcleanupconfirmmessage'] = 'Удалить без возможности восстановления загруженный ZIP-архив, рабочие файлы и записи импорта № {$a}? Опубликованные уроки останутся в Moodle. После подтверждения возобновить импорт нельзя.';
$string['importcleanupconfirmtitle'] = 'Удаление данных импорта';
$string['importcleanupdiagnostic'] = 'Диагностика очистки';
$string['importconfirmchoice'] = 'Подтвердить выбор';
$string['importconfirmcreatecourse'] = 'Подтвердить создание курса';
$string['importcourse'] = 'Курс';
$string['importcoursecategory'] = 'Категория курса';
$string['importcoursechoicerequired'] = 'Не удалось применить выбор курса. Проверьте доступные варианты и подтвердите выбор снова.';
$string['importcoursenotset'] = 'Не назначен';
$string['importcourseshortname'] = 'Краткое название курса';
$string['importcoursevisible'] = 'Показать новый курс после успешного импорта';
$string['importcreated'] = 'Дата загрузки';
$string['importdefer_budget'] = 'Ожидается новый запуск задачи с достаточным временем для продолжения.';
$string['importdefer_lock'] = 'Ожидается завершение другой операции с этим курсом или уроком.';
$string['importdefer_nativedelete'] = 'Ожидается, пока Moodle завершит удаление неопубликованного элемента курса.';
$string['importdefer_reservation'] = 'Ожидается завершение другого импорта, который подготавливает тот же урок.';
$string['importdetails'] = 'Сведения об импорте';
$string['importdiagnostic'] = 'Диагностика импорта';
$string['importdiagnosticactual'] = 'Фактическое значение';
$string['importdiagnosticbodyindex'] = 'Индекс в содержимом';
$string['importdiagnosticbyteoffset'] = 'Смещение в байтах';
$string['importdiagnosticcode'] = 'Код диагностики';
$string['importdiagnosticcolumn'] = 'Столбец';
$string['importdiagnosticentryname'] = 'Запись пакета';
$string['importdiagnosticfield'] = 'Поле';
$string['importdiagnosticfirstindex'] = 'Индекс первой записи';
$string['importdiagnosticlimit'] = 'Ограничение';
$string['importdiagnosticline'] = 'Строка';
$string['importdiagnosticnodesourceid'] = 'Исходный идентификатор узла';
$string['importdiagnosticoperation'] = 'Операция';
$string['importdiagnosticpointer'] = 'Указатель JSON';
$string['importdiagnosticreason'] = 'Причина';
$string['importdiagnosticsecondindex'] = 'Индекс второй записи';
$string['importdiagnosticsubjectid'] = 'Идентификатор затронутой записи';
$string['importfilename'] = 'Файл пакета';
$string['importfilesize'] = 'Размер пакета';
$string['importfinished'] = 'Время завершения';
$string['importfirstchoices'] = 'К первым вариантам';
$string['importinitiator'] = 'Кто загрузил';
$string['importio'] = 'Не удалось выполнить операцию с хранилищем импорта.';
$string['importjob'] = 'Импорт № {$a}';
$string['importlessonprogress'] = 'Подготовлено уроков — {$a->prepared} из {$a->planned}. Опубликовано уроков — {$a->published} из {$a->planned}.';
$string['importlistempty'] = 'Нет импортов для отображения.';
$string['importmode'] = 'Режим импорта';
$string['importmode_add'] = 'Добавление уроков';
$string['importmode_replace'] = 'Замена уроков';
$string['importmodified'] = 'Последнее изменение';
$string['importmorecandidates'] = 'Показать ещё варианты';
$string['importnativedeletetimeout'] = 'Moodle не завершил удаление неопубликованного элемента курса за время ожидания очистки.';
$string['importnocandidates'] = 'На этой странице нет доступных вариантов.';
$string['importpause'] = 'Приостановить импорт';
$string['importpauseaccepted'] = 'Импорт приостановлен.';
$string['importpendingaction'] = 'Требуется действие';
$string['importpermissiondenied'] = 'У инициатора импорта больше нет разрешений, необходимых для продолжения.';
$string['importphase'] = 'Этап';
$string['importphase_checking'] = 'Проверка пакета';
$string['importphase_cleaning'] = 'Очистка';
$string['importphase_planning'] = 'Планирование';
$string['importphase_preparing'] = 'Подготовка уроков';
$string['importphase_publishing'] = 'Публикация уроков';
$string['importpieceprogress'] = 'Выполнено шагов импорта — {$a->done} из {$a->planned}.';
$string['importprofilelimit'] = 'Операция импорта превышает ограничение сайта на размер, сложность или время выполнения.';
$string['importpurgeconflict'] = 'Защищённые файлы, связанные записи или неподтверждённая принадлежность данных помешали удалить журнал импорта.';
$string['importpurgefailed'] = 'Достигнут предел попыток удаления журнала импорта.';
$string['importresume'] = 'Возобновить импорт';
$string['importresumeaccepted'] = 'Импорт возобновлён.';
$string['importretryexhausted'] = 'Достигнут предел попыток выполнения операции импорта.';
$string['imports'] = 'Импорт';
$string['importsection'] = 'Раздел курса';
$string['importstatus'] = 'Статус';
$string['importstatus_awaitingchoice'] = 'Ожидает выбора';
$string['importstatus_cleanupblocked'] = 'Необратимая очистка заблокирована';
$string['importstatus_cleanuprequested'] = 'Запрошена необратимая очистка';
$string['importstatus_done'] = 'Завершён';
$string['importstatus_failed'] = 'Завершился с ошибкой';
$string['importstatus_paused'] = 'Приостановлен';
$string['importstatus_purging'] = 'Выполняется необратимая очистка';
$string['importstatus_queued'] = 'В очереди';
$string['importstatus_retrying'] = 'Ожидает повторной попытки';
$string['importstatus_running'] = 'Выполняется';
$string['importsubsection'] = 'Подраздел курса';
$string['importviewreportname'] = 'Открыть отчёт об импорте № {$a}';
$string['importworkspacemissing'] = 'Рабочий файл или сохранённая контрольная точка импорта отсутствует, неполна или противоречива.';
$string['importzip'] = 'Пакет уроков (ZIP)';
$string['importzip_help'] = 'Загрузите ZIP-архив с файлом manifest.json и перечисленными в нём JSON-файлами уроков. Максимальный размер пакета — 256 МиБ. На сайте может действовать меньший предел загрузки.';
$string['importzipreference'] = 'Загрузите сам ZIP-файл. Ссылки на другие файлы импортировать нельзя.';
$string['manualcreationdisabled'] = 'Чтобы создать урок SmoothLingua, загрузите пакет уроков на странице импорта SmoothLingua в разделе администрирования сайта.';
$string['pluginname'] = 'SmoothLingua';
$string['reviewoverview'] = 'Обзор проверок';
$string['smoothlingua:import'] = 'Импортировать пакеты уроков SmoothLingua';
$string['submitimport'] = 'Поставить импорт в очередь';
