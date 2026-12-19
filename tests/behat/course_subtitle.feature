@mod @mod_smoothlingua @javascript @_file_upload
Feature: SmoothLingua subtitles and the language lesson type in Moodle
  Moodle shows the published author subtitle under the activity name for users who can open it.
  Moodle localises the activity type and preserves the author title.

  Background:
    Given the following "users" exist:
      | username   | firstname | lastname | email                  | lang |
      | teacher-en | Teacher   | English  | teacher-en@example.com | en   |
      | reader-en  | Reader    | English  | reader-en@example.com  | en   |
      | member     | Group     | Reader   | member@example.com     | en   |
    And I change window size to "large"

  @smoothlingua_c01
  Scenario Outline: C01 A native course card displays only a meaningful literal subtitle
    Given the Behat site has the enabled Moodle language pack "<lang>"
    And the following "users" exist:
      | username | firstname | lastname | email              | lang   |
      | reader   | Reader    | Coast    | reader@example.com | <lang> |
    And the following "courses" exist:
      | fullname      | shortname | format   | numsections |
      | Subtitle lab  | SL        | <format> | 1           |
    And the following "course enrolments" exist:
      | user   | course | role    |
      | reader | SL     | student |
    And the "urltolink" filter is "on"
    And I log in as "admin"
    And I upload the course subtitle archive "literal-cases.zip" as "literal" into "SL"
    And the SmoothLingua lesson "Урок SmoothLingua: Côte d’Azur" in "SL" has a native introduction with a file
    And I log out
    When I am on the "SL" "Course" page logged in as "reader"
    Then "html[lang='<lang>']" "css_element" should exist
    And the Moodle card and course index should keep the authored lesson name "Урок SmoothLingua: Côte d’Azur"
    And the Moodle card for "Урок SmoothLingua: Côte d’Azur" should have the literal SmoothLingua subtitle "Sous  le & &#65; <em>ciel</em> https://example.invalid"
    And the Moodle card for "Zero subtitle" should have the literal SmoothLingua subtitle "0"
    And the Moodle card for "Null subtitle" should have the literal SmoothLingua subtitle ""
    And ".activity-altcontent" "css_element" should not exist in the "Null subtitle" "activity"
    And the Moodle card for "Empty subtitle" should have the literal SmoothLingua subtitle ""
    And ".activity-altcontent" "css_element" should not exist in the "Empty subtitle" "activity"
    And the Moodle card for "Whitespace subtitle" should have the literal SmoothLingua subtitle ""
    And ".activity-altcontent" "css_element" should not exist in the "Whitespace subtitle" "activity"
    And the Moodle card for "Absent subtitle" should have the literal SmoothLingua subtitle ""
    And ".activity-altcontent" "css_element" should not exist in the "Absent subtitle" "activity"
    And I should not see "Formatted introduction" in the "Урок SmoothLingua: Côte d’Azur" "activity"
    And "Introduction file" "link" should not exist in the "Урок SmoothLingua: Côte d’Azur" "activity"
    When I open the SmoothLingua lesson "Урок SmoothLingua: Côte d’Azur" from its Moodle card
    Then the open SmoothLingua lesson should have only one H1 named "Урок SmoothLingua: Côte d’Azur"
    When I log out
    And I am on the "SL" "Course" page logged in as "admin"
    And I turn editing mode on
    And I open "Урок SmoothLingua: Côte d’Azur" actions menu
    And I choose "Edit settings" in the open action menu
    And I set the field "Display description on course page" to "1"
    And I press "Save and return to course"
    And I log out
    And I am on the "SL" "Course" page logged in as "reader"
    Then the Moodle card for "Урок SmoothLingua: Côte d’Azur" should have the literal SmoothLingua subtitle "Sous  le & &#65; <em>ciel</em> https://example.invalid"
    And the Moodle card for "Урок SmoothLingua: Côte d’Azur" should show its formatted introduction and downloadable file
    And the Moodle card and course index should keep the authored lesson name "Урок SmoothLingua: Côte d’Azur"

    Examples:
      | format | lang |
      | topics | en   |
      | weeks  | ru   |

  @smoothlingua_c02
  Scenario Outline: C02 A warmed course cache respects each user's access and keeps completion
    Given the following config values are set as admin:
      | enableavailability | 1 |
      | enablecompletion   | 1 |
    And the following "courses" exist:
      | fullname       | shortname | format | numsections | initsections | enablecompletion | showcompletionconditions |
      | Access lab     | SL        | topics | 1           | 1            | 1                | 1                        |
    And the following "course enrolments" exist:
      | user       | course | role           |
      | teacher-en | SL     | editingteacher |
      | reader-en  | SL     | student        |
      | member     | SL     | student        |
    And the following "groups" exist:
      | name         | course | idnumber |
      | Coast group  | SL     | coast    |
    And the following "group members" exist:
      | user   | group |
      | member | coast |
    And I log in as "admin"
    And I upload the course subtitle archive "restricted.zip" as "restrictions" into "SL"
    And the SmoothLingua lesson "Group lesson" is restricted to group "Coast group" with completion in "SL"
    And the published SmoothLingua lesson "Concealed activity" is hidden in "SL"
    And the published SmoothLingua lesson "Concealed chapter" is placed in hidden section 1 of "SL"
    And I log out
    When I am on the "SL" "Course" page logged in as "<first>"
    Then the Moodle card for "Group lesson" should have the literal SmoothLingua subtitle "<firstsubtitle>"
    When I log out
    And I am on the "SL" "Course" page logged in as "<second>"
    Then the Moodle card for "Group lesson" should have the literal SmoothLingua subtitle "<secondsubtitle>"
    When I log out
    And I am on the "SL" "Course" page logged in as "teacher-en"
    Then the Moodle card for "Concealed activity" should have the literal SmoothLingua subtitle "Private activity subtitle"
    And the Moodle card for "Concealed chapter" should have the literal SmoothLingua subtitle "Private chapter subtitle"
    When I log out
    And I am on the "SL" "Course" page logged in as "reader-en"
    Then I should see "You belong to Coast group" in the "Group lesson" "activity"
    And "a[href*='/mod/smoothlingua/view.php']" "css_element" should not exist in the "Group lesson" "activity"
    And the Moodle course response should omit SmoothLingua author text "Private group subtitle"
    And the Moodle course response should omit SmoothLingua author text "Private activity subtitle"
    And the Moodle course response should omit SmoothLingua author text "Private chapter subtitle"
    And "[data-activityname='Concealed activity']" "css_element" should not exist
    And "[data-activityname='Concealed chapter']" "css_element" should not exist
    When I log out
    And I am on the "SL" "Course" page logged in as "member"
    Then the Moodle card for "Group lesson" should have the literal SmoothLingua subtitle "Private group subtitle"
    When I click on "[data-region='completionrequirements'] button" "css_element" in the "Group lesson" "activity"
    Then I should see "Complete all required tasks" in the "Group lesson" "activity"
    And I press the escape key
    When I open the SmoothLingua lesson "Group lesson" from its Moodle card
    Then the open SmoothLingua lesson should have only one H1 named "Group lesson"

    Examples:
      | first      | firstsubtitle          | second     | secondsubtitle         |
      | teacher-en | Private group subtitle | reader-en  |                        |
      | reader-en  |                        | teacher-en | Private group subtitle |

  @smoothlingua_c03
  Scenario: C03 Replacing a published package refreshes only the selected course
    Given the following "courses" exist:
      | fullname        | shortname | format |
      | Coastline one   | K1        | topics |
      | Coastline two   | K2        | weeks  |
    And the following "course enrolments" exist:
      | user      | course | role    |
      | reader-en | K1     | student |
      | reader-en | K2     | student |
    And I log in as "admin"
    And I upload the course subtitle archive "coast-v1.zip" as "first copy" into "K1"
    And I upload the course subtitle archive "coast-v1.zip" as "second copy" into "K2"
    And I log out
    When I am on the "K1" "Course" page logged in as "reader-en"
    Then the Moodle card for "Урок SmoothLingua: Côte d’Azur" should have the literal SmoothLingua subtitle "Original coastline subtitle"
    And I remember the Moodle course cache and link for "Урок SmoothLingua: Côte d’Azur" in "K1"
    When I am on the "K2" "Course" page
    Then the Moodle card for "Урок SmoothLingua: Côte d’Azur" should have the literal SmoothLingua subtitle "Original coastline subtitle"
    And I remember the Moodle course cache and link for "Урок SmoothLingua: Côte d’Azur" in "K2"

    When I log out
    And I log in as "admin"
    And I upload the course subtitle archive "coast-v2.zip" as "changed subtitle" into "K1"
    And I log out
    And I am on the "K1" "Course" page logged in as "reader-en"
    Then the Moodle card for "Урок SmoothLingua: Côte d’Azur" should have the literal SmoothLingua subtitle "Revised coastline subtitle"
    And the Moodle link for "Урок SmoothLingua: Côte d’Azur" in "K1" should be unchanged and the course cache should be "newer"
    When I am on the "K2" "Course" page
    Then the Moodle card for "Урок SmoothLingua: Côte d’Azur" should have the literal SmoothLingua subtitle "Original coastline subtitle"
    And the Moodle link for "Урок SmoothLingua: Côte d’Azur" in "K2" should be unchanged and the course cache should be "unchanged"

    When I log out
    And I log in as "admin"
    And I upload the course subtitle archive "coast-v3.zip" as "removed subtitle" into "K1"
    And I log out
    And I am on the "K1" "Course" page logged in as "reader-en"
    Then the Moodle card for "Урок SmoothLingua: Côte d’Azur" should have the literal SmoothLingua subtitle ""
    And the Moodle link for "Урок SmoothLingua: Côte d’Azur" in "K1" should be unchanged and the course cache should be "newer"
    When I am on the "K2" "Course" page
    Then the Moodle card for "Урок SmoothLingua: Côte d’Azur" should have the literal SmoothLingua subtitle "Original coastline subtitle"
    And the Moodle link for "Урок SmoothLingua: Côte d’Azur" in "K2" should be unchanged and the course cache should be "unchanged"

    When I log out
    And I log in as "admin"
    And I upload the course subtitle archive "coast-v4.zip" as "restored subtitle" into "K1"
    And I log out
    And I am on the "K1" "Course" page logged in as "reader-en"
    Then the Moodle card for "Урок SmoothLingua: Côte d’Azur" should have the literal SmoothLingua subtitle "Restored coastline subtitle"
    And the Moodle link for "Урок SmoothLingua: Côte d’Azur" in "K1" should be unchanged and the course cache should be "newer"
    And the Moodle card and course index should keep the authored lesson name "Урок SmoothLingua: Côte d’Azur"
    When I open the SmoothLingua lesson "Урок SmoothLingua: Côte d’Azur" from its Moodle card
    Then the open SmoothLingua lesson should have only one H1 named "Урок SmoothLingua: Côte d’Azur"
    When I am on the "K2" "Course" page
    Then the Moodle card for "Урок SmoothLingua: Côte d’Azur" should have the literal SmoothLingua subtitle "Original coastline subtitle"
    And the Moodle link for "Урок SmoothLingua: Côte d’Azur" in "K2" should be unchanged and the course cache should be "unchanged"

  @smoothlingua_c04
  Scenario Outline: C04 Moodle translates the activity type and leaves the same lesson title in both languages
    Given the Behat site has the enabled Moodle language pack "ru"
    And the following "users" exist:
      | username | firstname | lastname | email               | lang   |
      | teacher  | Teacher   | Coast    | teacher@example.com | <lang> |
      | reader   | Reader    | Coast    | reader@example.com  | <lang> |
    And the following "courses" exist:
      | fullname     | shortname | format |
      | Language lab | SL        | topics |
    And the following "course enrolments" exist:
      | user    | course | role           |
      | teacher | SL     | editingteacher |
      | reader  | SL     | student        |
    And I log in as "admin"
    And I upload the course subtitle archive "coast-v1.zip" as "localised type" into "SL"
    When I visit "/admin/modules.php?lang=<lang>"
    Then "html[lang='<lang>']" "css_element" should exist
    And I should see "<type>" in the "//table[@id='modules']//tr[.//a[contains(@href, 'modulelist=smoothlingua')]]/td[1]" "xpath_element"
    When I am on the "SL" "Course" page
    And I turn Moodle editing mode on in the current interface language
    Then "html[lang='<lang>']" "css_element" should exist
    When I open the activity chooser
    Then "//*[@role='dialog']//*[@role='tabpanel' and @data-region='all']//*[@role='menuitem' and @data-internal='smoothlingua' and @aria-label='<type>']//a[@data-action='add-chooser-option' and normalize-space(.)='<type>']" "xpath_element" should be visible
    When I click on "[role='dialog'] [role='tabpanel'][data-region='all'] [data-internal='smoothlingua'] button[data-action='show-option-summary']" "css_element"
    Then "//*[@role='dialog']//*[@data-region='summary-header']/h3[normalize-space(.)='<type>']" "xpath_element" should be visible
    And I should see "<summary>" in the "help" "core_course > Activity chooser screen"
    And I should see "<help>" in the "help" "core_course > Activity chooser screen"
    When I press the escape key
    And I visit "/?lang=en"
    And I log out
    And I am on the "SL" "Course" page logged in as "teacher"
    And I turn Moodle editing mode on in the current interface language
    Then "html[lang='<lang>']" "css_element" should exist
    And "[data-activityname='Урок SmoothLingua: Côte d’Azur'] img[data-region='activity-icon'][title='<type>']" "css_element" should exist
    When I open "Урок SmoothLingua: Côte d’Azur" actions menu
    And I open the Moodle settings from the menu of SmoothLingua lesson "Урок SmoothLingua: Côte d’Azur"
    Then the page title should contain "<editverb> <type> | Урок SmoothLingua: Côte d’Azur"
    And the field "name" matches value "Урок SmoothLingua: Côte d’Azur"
    When I log out
    And I am on the "SL" "Course" page logged in as "reader"
    Then "html[lang='<lang>']" "css_element" should exist
    And the Moodle card and course index should keep the authored lesson name "Урок SmoothLingua: Côte d’Azur"
    When I open the SmoothLingua activity index for course "SL"
    Then the SmoothLingua activity index should have the heading "<plural>" and author link "Урок SmoothLingua: Côte d’Azur"
    When I follow "Урок SmoothLingua: Côte d’Azur"
    Then the open SmoothLingua lesson should have only one H1 named "Урок SmoothLingua: Côte d’Azur"
    When I open Moodle course "SL" in interface language "<other>"
    Then "html[lang='<other>']" "css_element" should exist
    And the Moodle card and course index should keep the authored lesson name "Урок SmoothLingua: Côte d’Azur"
    When I open the SmoothLingua activity index for course "SL"
    Then the SmoothLingua activity index should have the heading "<otherplural>" and author link "Урок SmoothLingua: Côte d’Azur"
    When I follow "Урок SmoothLingua: Côte d’Azur"
    Then the open SmoothLingua lesson should have only one H1 named "Урок SmoothLingua: Côte d’Azur"

    Examples:
      | lang | other | editverb      | type           | plural           | otherplural      | summary                                                            | help                                                                                                                                                                                |
      | en   | ru    | Edit          | Language lesson | Language lessons | Языковые уроки  | Display the pages, exercises and files of an imported language lesson. | A language lesson displays pages, exercises and files from an imported lesson package. In Site administration, open the Language lesson category and choose Import a new course to import a package. |
      | ru   | en    | Редактировать | Языковой урок  | Языковые уроки   | Language lessons | Показывает страницы, упражнения и файлы импортированного языкового урока. | Языковой урок показывает страницы, упражнения и файлы из импортированного пакета. Чтобы загрузить пакет, в администрировании сайта откройте категорию «Языковой урок» и выберите «Импорт нового курса». |
