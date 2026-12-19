<?php
// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

declare(strict_types=1);

namespace mod_smoothlingua\local\import;

use advanced_testcase;
use core\exception\moodle_exception;
use Dom\HTMLDocument;
use mod_smoothlingua\form\choice_form;
use moodle_url;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Проверяет границу Moodle Forms для ответов выбора цели и размещения.
 *
 * @package mod_smoothlingua
 * @category test
 * @copyright 2026 SmoothLingua
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(choice_form::class)]
final class choice_form_test extends advanced_testcase {
    /** Готовит аутентифицированную сессию и полномочия для обеих веток формы. */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
    }

    /** Выбор существующей цели передаёт только ID и трёхзначное намерение видимости. */
    #[DataProvider('existing_visibility')]
    public function test_existing_course_choice_is_canonical(array $visibilitypost, ?bool $visible): void {
        $target = self::getDataGenerator()->create_course();
        $post = ['type' => 'course', 'courseid' => (string) $target->id] + $visibilitypost;
        $form = $this->post_choice('/mod/smoothlingua/import.php', $post);

        self::assertSame([
            'choiceversion' => 5,
            'choice' => ['type' => 'course', 'courseid' => (int) $target->id, 'visible' => $visible],
        ], $form->get_choice());
    }

    /** @return array<string, array{array<string, string>, ?bool}> Параметры POST и их значения в DTO. */
    public static function existing_visibility(): array {
        return [
            'keep' => [['visible' => 'keep'], null],
            'hidden' => [['visible' => '0'], false],
            'shown' => [['visible' => '1'], true],
            'disabled' => [[], null],
        ];
    }

    /** Новый курс принимает нативные поля и сохраняет нулевой формат текста редактора. */
    #[DataProvider('creation_visibility')]
    public function test_creation_choice_is_canonical(array $visibilitypost, bool $visible): void {
        $category = self::getDataGenerator()->create_category();
        $draftid = file_get_unused_draft_itemid();
        $post = [
            'type' => 'createcourse',
            'categoryid' => (string) $category->id,
            'fullname' => 'Полное имя курса',
            'shortname' => 'COURSE-TEST',
            'summary_editor' => ['text' => 'Описание', 'format' => '0', 'itemid' => (string) $draftid],
        ] + $visibilitypost;
        $form = $this->post_choice('/mod/smoothlingua/import.php', $post);

        self::assertSame([
            'choiceversion' => 5,
            'choice' => [
                'type' => 'createcourse',
                'categoryid' => (int) $category->id,
                'fullname' => 'Полное имя курса',
                'shortname' => 'COURSE-TEST',
                'visible' => $visible,
                'summaryeditor' => ['text' => 'Описание', 'format' => (int) FORMAT_MOODLE, 'itemid' => $draftid],
            ],
        ], $form->get_choice());
    }

    /** @return array<string, array{array<string, string>, bool}> Видимость нового курса. */
    public static function creation_visibility(): array {
        return [
            'hidden' => [['visible' => '0'], false],
            'shown' => [['visible' => '1'], true],
            'disabled' => [[], false],
        ];
    }

    /** Размещение из карточки сохраняет ID и версию формы, даже когда варианты ещё не перечитаны. */
    #[DataProvider('placement_answers')]
    public function test_placement_choice_is_canonical(array $post, array $choice): void {
        $form = $this->post_choice('/mod/smoothlingua/imports.php', $post);
        self::assertSame(['choiceversion' => 5, 'choice' => $choice], $form->get_choice());
    }

    /** @return array<string, array{array<string, string>, array<string, int|string>}> Два вида размещения. */
    public static function placement_answers(): array {
        return [
            'root' => [
                ['type' => 'root', 'sectionid' => '12'],
                ['type' => 'root', 'sectionid' => 12],
            ],
            'scope' => [
                ['type' => 'scope', 'planscopeid' => '9', 'sectionid' => '12'],
                ['type' => 'scope', 'planscopeid' => 9, 'sectionid' => 12],
            ],
        ];
    }

    /** Скрытый ID формы и необработанные значения проверяются до построения DTO. */
    #[DataProvider('invalid_placement_submissions')]
    public function test_rejects_invalid_hidden_choice_fields(array $overrides): void {
        $post = $overrides + ['type' => 'root', 'sectionid' => '12'];
        self::assertNull($this->post_choice('/mod/smoothlingua/imports.php', $post)->get_choice());
    }

    /** @return array<string, array{array<string, mixed>}> Поля, которые нельзя исправлять неявным приведением. */
    public static function invalid_placement_submissions(): array {
        return [
            'different import ID' => [['importid' => '18']],
            'array import ID' => [['importid' => ['17']]],
            'zero import ID' => [['importid' => '0']],
            'padded import ID' => [['importid' => '017']],
            'overflowing version' => [['choiceversion' => '92233720368547758070']],
            'noncanonical section ID' => [['sectionid' => '12.0']],
            'unexpected answer type' => [['type' => 'unexpected']],
            'editor on a placement answer' => [['summary_editor' => ['text' => '', 'format' => '0', 'itemid' => '12']]],
        ];
    }

    /** Существующая цель не принимает создание или произвольное значение видимости через поля формы. */
    #[DataProvider('invalid_course_submissions')]
    public function test_rejects_unexpected_existing_course_fields(array $overrides): void {
        $target = self::getDataGenerator()->create_course();
        $post = $overrides + ['type' => 'course', 'courseid' => (string) $target->id, 'visible' => 'keep'];
        self::assertNull($this->post_choice('/mod/smoothlingua/import.php', $post)->get_choice());
    }

    /** @return array<string, array{array<string, mixed>}> Неподдерживаемые входные значения выбора курса. */
    public static function invalid_course_submissions(): array {
        return [
            'visibility not in the select' => [['visible' => 'true']],
            'editor on an existing target' => [['summary_editor' => ['text' => '', 'format' => '0', 'itemid' => '12']]],
        ];
    }

    /** Вложенный формат редактора проверяется перед преобразованием в целое. */
    public function test_rejects_noncanonical_editor_format(): void {
        $category = self::getDataGenerator()->create_category();
        $post = [
            'type' => 'createcourse',
            'categoryid' => (string) $category->id,
            'fullname' => 'Full name',
            'shortname' => 'QA-COURSE',
            'visible' => '0',
            'summary_editor' => ['text' => 'Описание', 'format' => '00', 'itemid' => (string) file_get_unused_draft_itemid()],
        ];
        self::assertNull($this->post_choice('/mod/smoothlingua/import.php', $post)->get_choice());
    }

    /** GET с маркером и теми же значениями не считается отправкой штатной POST-формы. */
    public function test_get_does_not_submit_the_placement_form(): void {
        $form = $this->post_choice('/mod/smoothlingua/imports.php', ['type' => 'root', 'sectionid' => '12'], 'get');
        self::assertFalse($form->is_submitted());
        self::assertNull($form->get_choice());
    }

    /** Штатная отметка формы не заменяет действующий sesskey. */
    #[DataProvider('invalid_session_keys')]
    public function test_choice_post_requires_sesskey(array $credentials, string $errorcode): void {
        $url = new moodle_url('/mod/smoothlingua/imports.php', ['id' => 17, 'action' => 'choice']);
        $customdata = ['importid' => 17, 'submission' => true, 'types' => ['root', 'scope']];
        $_POST = ['importid' => '17', 'choiceversion' => '5', 'type' => 'root', 'sectionid' => '12'];
        $marker = $this->form_marker(new choice_form($url, $customdata));
        $_POST[$marker] = 1;
        $_POST += $credentials;

        try {
            new choice_form($url, $customdata);
            self::fail('Ожидался отказ Moodle Forms для недействительного сеанса.');
        } catch (moodle_exception $error) {
            self::assertSame($errorcode, $error->errorcode);
        }
    }

    /** @return array<string, array{array<string, string>, string}> Отсутствующий и неверный ключ Moodle. */
    public static function invalid_session_keys(): array {
        return [
            'missing' => [[], 'missingparam'],
            'incorrect' => [['sesskey' => 'invalid-session-key'], 'invalidsesskey'],
        ];
    }

    /**
     * Отправляет форму через штатный маркер Moodle, без свежей проекции вариантов.
     *
     * @param string $route Вход выбора цели либо размещения.
     * @param array<string, mixed> $post Необработанные поля формы.
     * @param string $method Метод запроса.
     * @return choice_form Форма с полученными полями.
     */
    private function post_choice(string $route, array $post, string $method = 'post'): choice_form {
        $url = new moodle_url($route, ['id' => 17, 'action' => 'choice']);
        $customdata = ['importid' => 17, 'submission' => true];
        if ($route === '/mod/smoothlingua/import.php') {
            $type = $post['type'];
            $customdata += ['types' => [$type], 'marker' => '_' . $type];
        } else {
            $customdata += ['types' => ['root', 'scope']];
        }
        $post += ['importid' => '17', 'choiceversion' => '5'];
        if ($method === 'post') {
            $_POST = $post;
        }
        $marker = $this->form_marker(new choice_form($url, $customdata));
        choice_form::mock_submit($post, [], $method, substr($marker, strlen('_qf__')));
        return new choice_form($url, $customdata);
    }

    /**
     * Читает отметку, которую Moodle вывел для конкретного варианта формы.
     *
     * @param choice_form $form Форма выбора.
     * @return string Имя скрытого поля отметки.
     */
    private function form_marker(choice_form $form): string {
        $document = HTMLDocument::createFromString($form->render(), LIBXML_NOERROR, 'UTF-8');
        $marker = $document->querySelector('input[type="hidden"][name^="_qf__"]');
        self::assertNotNull($marker);
        return $marker->getAttribute('name');
    }
}
