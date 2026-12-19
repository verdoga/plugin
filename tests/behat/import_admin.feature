@mod_smoothlingua @mod_smoothlingua_import_admin @javascript @_file_upload @editor_tiny
Feature: Administer SmoothLingua imports

  Background:
    Given the following "users" exist:
      | username | lang | timezone |
      | alice    | en   | UTC      |
      | bob      | en   | UTC      |
      | clara    | ru   | UTC      |
      | config   | en   | UTC      |
      | upload   | en   | UTC      |
    And the following "users" exist:
      | username | firstname | lastname | lang | timezone |
      | learner  | Alex      | Walker   | en   | UTC      |
    And the following "roles" exist:
      | shortname       |
      | importer        |
      | configuser      |
      | uploaduser      |
      | importpublisher |
    And the following "role capabilities" exist:
      | role       | moodle/site:config | mod/smoothlingua:import | moodle/course:manageactivities | mod/smoothlingua:addinstance | moodle/course:update |
      | importer   | allow              | allow                   | allow                          | allow                        | allow                |
      | configuser | allow              |                         |                                |                              |                      |
      | uploaduser |                    | allow                   |                                |                              |                      |
    And the following "role capabilities" exist:
      | role            | moodle/course:activityvisibility |
      | importpublisher | allow                            |
    And the following "role assigns" exist:
      | user   | role       | contextlevel | reference |
      | alice  | importer   | System       |           |
      | bob    | importer   | System       |           |
      | clara  | importer   | System       |           |
      | config | configuser | System       |           |
      | upload | uploaduser | System       |           |
    And the following config values are set as admin:
      | message_provider_mod_smoothlingua_importnotification_enabled | popup | message |
    And the following "categories" exist:
      | name            | idnumber     |
      | Imported trails | importedtrail|
    And the following "courses" exist:
      | shortname | fullname    | format | numsections |
      | MATCHA    | Trail Topics| topics | 2           |
      | MATCHB    | Trail Weeks | weeks  | 2           |
    And the following "course enrolments" exist:
      | user    | course | role    |
      | learner | MATCHA | student |
      | learner | MATCHB | student |

  @sl_import_i01
  Scenario Outline: I01 Administration separates upload, reports, and placement decisions
    Given I log in as "admin"
    When I visit "/admin/category.php?category=modsmoothlingua&lang=<lang>"
    Then "html[lang='<lang>']" "css_element" should exist
    And I should see "4" node occurrences of type "h3" in the "#adminsettings" "css_element"
    And "<overview>" "link" should exist in the "#adminsettings" "css_element"
    And "<settings>" "link" should exist in the "#adminsettings" "css_element"
    When I click on "<overview>" "link" in the "#adminsettings" "css_element"
    Then the url should match "/mod/smoothlingua/reviewoverview\.php$"
    When I visit "/admin/category.php?category=modsmoothlingua"
    And I click on "<settings>" "link" in the "#adminsettings" "css_element"
    Then the url should match "/admin/settings\.php\?section=modsettingsmoothlingua$"
    When I add a "smoothlingua" activity to course "Trail Topics" section "0"
    And I follow "<upload>"
    Then the url should match "/mod/smoothlingua/import\.php$"
    When I visit "/admin/category.php?category=modsmoothlingua"
    And I click on "<tasks>" "link" in the "#adminsettings" "css_element"
    Then the url should match "/mod/smoothlingua/imports\.php$"
    And I should see "<empty>"
    And "input[name='zipfile']" "css_element" should not exist
    And "<queue>" "button" should not exist
    When I visit "/admin/category.php?category=modsmoothlingua"
    And I click on "<upload>" "link" in the "#adminsettings" "css_element"
    Then the url should match "/mod/smoothlingua/import\.php$"
    And "input[type='hidden'][name='action'][value='upload']" "css_element" should exist in the "form[method='post'][action$='/mod/smoothlingua/import.php']" "css_element"
    And "#id_zipfile[type='hidden'][name='zipfile']" "css_element" should exist in the "form[method='post'][action$='/mod/smoothlingua/import.php']" "css_element"
    And "#region-main table.generaltable" "css_element" should not exist
    When I attach SmoothLingua import fixture "trail.zip"
    And I press "<queue>"
    Then I remember the accepted SmoothLingua import as "first"
    And the SmoothLingua report identifies package "first"
    When I reload the page
    Then SmoothLingua import "first" should target "none"
    When I run Moodle import tasks for "first" until target choice
    And I reload the page
    And I follow "<choose>"
    Then the url should match "/mod/smoothlingua/import\.php\?id=[1-9][0-9]*$"
    When I select SmoothLingua target course "MATCHA"
    And I press "<confirm>"
    Then the SmoothLingua report identifies package "first"
    When I run Moodle import tasks for "first" until layout choice
    And I reload the page
    Then "//form[@method='post' and substring(@action, string-length(@action) - string-length('/mod/smoothlingua/imports.php') + 1) = '/mod/smoothlingua/imports.php' and .//input[@type='hidden' and @name='action' and @value='choice'] and .//input[@type='hidden' and @name='type' and @value='root']]//select[@name='sectionid']" "xpath_element" should exist
    When I complete SmoothLingua import "first" through its layout forms
    Then I should see "<done>"
    When I visit "/mod/smoothlingua/imports.php"
    Then I should see "trail.zip"
    And "input[name='zipfile']" "css_element" should not exist

    Examples:
      | lang | overview       | settings  | tasks                 | upload                 | empty                           | queue                     | choose                | confirm            | done       |
      | en   | Review overview| Settings  | Import tasks          | Import a new course    | There are no imports to display.| Queue import              | Choose the target course | Confirm selection | Completed  |
      | ru   | Обзор проверок | Настройки | Текущие задачи импорта| Импорт нового курса    | Нет импортов для отображения.   | Поставить импорт в очередь| Выбрать целевой курс   | Подтвердить выбор  | Завершён   |

  @sl_import_i02
  Scenario Outline: I02 The real import routes enforce both permissions and job ownership
    Given I log in as "alice"
    And I queue SmoothLingua fixture "trail.zip" as "alice job" through the upload form
    And I run Moodle import tasks for "alice job" until target choice
    And I log out
    And I log in as "bob"
    And I queue SmoothLingua fixture "trail & notes.zip" as "bob job" through the upload form
    And I log out
    When I log in as "<viewer>"
    Then the SmoothLingua routes enforce "<access>" access to imports "alice job" and "bob job"

    Examples:
      | viewer | access         |
      | alice  | owner          |
      | bob    | another owner  |
      | admin  | administrator  |
      | config | site only      |
      | upload | import only    |

  @sl_import_i03
  Scenario: I03 The server rejects altered transport and honours only the first valid target choice
    Given the following "role assigns" exist:
      | user  | role            | contextlevel | reference |
      | alice | importpublisher | Course       | MATCHA    |
    And I log in as "alice"
    And I queue SmoothLingua fixture "trail.zip" as "protocol" through the upload form
    And I run Moodle import tasks for "protocol" until target choice
    And I reload the page
    And I follow "Choose the target course"
    And I select SmoothLingua target course "MATCHA"
    And I remember the SmoothLingua target POST form as "selection"
    When I send remembered SmoothLingua form "selection" with GET for "protocol" without changing the job
    And I send remembered SmoothLingua form "selection" with query-only fields for "protocol" without changing the job
    And I send remembered SmoothLingua form "selection" with missing sesskey for "protocol" without changing the job
    And I send remembered SmoothLingua form "selection" with wrong sesskey for "protocol" without changing the job
    And I send remembered SmoothLingua form "selection" with wrong route for "protocol" without changing the job
    And I send remembered SmoothLingua form "selection" with wrong import ID for "protocol" without changing the job
    Then SmoothLingua import "protocol" should target "none"
    When I press "Confirm selection"
    Then the SmoothLingua report identifies package "protocol"
    And SmoothLingua import "protocol" should target "MATCHA"
    When I send remembered SmoothLingua form "selection" with same choice for "protocol" without changing the job
    And I send remembered SmoothLingua form "selection" with different choice for "protocol" without changing the job
    And I complete SmoothLingua import "protocol" through its layout forms
    Then I should see "Completed"
    And SmoothLingua import "protocol" should target "MATCHA"

  @sl_import_i04
  Scenario Outline: I04 Upload validation and background package failure are distinct
    Given I log in as "admin"
    And I visit "/mod/smoothlingua/import.php?lang=<lang>"
    When I press "<queue>"
    Then I should see "<required>" in the "#fitem_id_zipfile" "css_element"
    And the url should match "/mod/smoothlingua/import\.php"
    When I attach SmoothLingua import fixture "invalid-manifest.zip"
    And I press "<queue>"
    Then I remember the accepted SmoothLingua import as "bad package"
    And the SmoothLingua report identifies package "bad package"
    When I run Moodle import tasks for "bad package" until failure
    And I reload the page
    Then I should see "<failed>"
    And I should see "<diagnostic>"
    And I should not see "Stack trace"
    And I should not see "Trail notebook"
    And SmoothLingua import "bad package" should target "none"

    Examples:
      | lang | queue                      | required    | failed                | diagnostic          |
      | en   | Queue import               | Required    | Failed                | Import diagnostic   |
      | ru   | Поставить импорт в очередь | Необходимо заполнить | Завершился с ошибкой  | Диагностика импорта |

  @sl_import_i05
  Scenario Outline: I05 All packages await an explicit target, regardless of exact name matches
    Given the following "courses" exist:
      | shortname | fullname | format | visible |
      | SOURCEA   | <first>  | topics | 1       |
      | SOURCEB   | <second> | topics | 1       |
      | SECRET    | Shared import course | topics | 0 |
    And 26 additional available Moodle courses exist for the import search
    And the following "role assigns" exist:
      | user  | role            | contextlevel | reference |
      | alice | importpublisher | Course       | MATCHB    |
    And I log in as "alice"
    When I queue SmoothLingua fixture "trail.zip" as "explicit" through the upload form
    Then I should see "Import steps completed: 0 of 1."
    When I press "Pause import"
    And I run all adhoc tasks
    And I reload the page
    Then I should see "Paused" in the "//dt[.='Status']/following-sibling::dd[1]" "xpath_element"
    And I should see "Import steps completed: 0 of 1."
    When I press "Resume import"
    Then I should see "Import resumed."
    When I run Moodle import tasks for "explicit" until target choice
    And I reload the page
    Then I should see "Lessons prepared: 0 of 1. Lessons published: 0 of 1."
    And SmoothLingua import "explicit" should target "none"
    When I follow "Choose the target course"
    Then the SmoothLingua course choice lists <matches> eligible exact matches
    And I should not see "SECRET"
    When I search SmoothLingua course options for "SOURCE"
    Then I should see "<first> (SOURCEA)"
    And I should see "<second> (SOURCEB)"
    When I search SmoothLingua course options for "SEARCH"
    And I follow "Show more choices"
    Then the url should match "/mod/smoothlingua/import\.php\?.*afterchoiceid=[1-9][0-9]*"
    When I search SmoothLingua course options for "MATCHB"
    Then the url should match "/mod/smoothlingua/import\.php\?(?!.*afterchoiceid=).*coursesearch=MATCHB"
    And I should see "Trail Weeks (MATCHB)"
    And I should not see "SOURCEA"
    When I select SmoothLingua target course "MATCHB"
    And I press "Confirm selection"
    Then the SmoothLingua report identifies package "explicit"
    And SmoothLingua import "explicit" should target "MATCHB"
    When I complete SmoothLingua import "explicit" through its layout forms
    Then I should see "Completed"
    And I should see "Trail Weeks"

    Examples:
      | matches | first                | second               |
      | 0       | First laboratory     | Second laboratory    |
      | 1       | Shared import course | Second laboratory    |
      | 2       | Shared import course | Shared import course |

  @sl_import_i06
  Scenario: I06 Independent copies accept the same source and replacement preserves only the selected CM
    Given I log in as "admin"
    When I queue SmoothLingua fixture "trail.zip" as "topics" through the upload form
    And I choose existing course "MATCHA" with visibility "keep" for SmoothLingua import "topics"
    And I complete SmoothLingua import "topics" through its layout forms
    Then publication of entry "l001.json" in SmoothLingua import "topics" is remembered as "topics copy"
    When I queue SmoothLingua fixture "trail.zip" as "weeks" through the upload form
    And I choose existing course "MATCHB" with visibility "keep" for SmoothLingua import "weeks"
    And I complete SmoothLingua import "weeks" through its layout forms
    Then publication of entry "l001.json" in SmoothLingua import "weeks" is remembered as "weeks copy"
    And SmoothLingua publications "topics copy" and "weeks copy" have independent identities
    When I queue SmoothLingua fixture "trail.zip" as "new course" through the upload form
    And I open the course choice for SmoothLingua import "new course"
    And I choose SmoothLingua creation category "Imported trails"
    And I fill the SmoothLingua new course names "Independent Trail" and "TRAILTHREE"
    And I press "Confirm course creation"
    And I complete SmoothLingua import "new course" through its layout forms
    Then publication of entry "l001.json" in SmoothLingua import "new course" is remembered as "new copy"
    And SmoothLingua publications "topics copy" and "new copy" have independent identities
    And SmoothLingua publications "weeks copy" and "new copy" have independent identities
    When I queue SmoothLingua fixture "trail.zip" as "same version" through the upload form
    And I choose existing course "MATCHA" with visibility "keep" for SmoothLingua import "same version"
    And I run Moodle import tasks for "same version" until failure
    And I reload the page
    Then I should see "Failed"
    And I should see "revisionmismatch"
    When I queue SmoothLingua fixture "trail-revision.zip" as "next version" through the upload form
    And I choose existing course "MATCHA" with visibility "keep" for SmoothLingua import "next version"
    And I complete SmoothLingua import "next version" through its layout forms
    Then publication of entry "l001.json" in SmoothLingua import "next version" is remembered as "revised copy"
    And SmoothLingua publication "revised copy" replaces the revision of "topics copy" in place
    When I log out
    And I log in as "learner"
    And I open remembered SmoothLingua publication "topics copy"
    Then I should see "Read the revised trail directions."
    When I open remembered SmoothLingua publication "weeks copy"
    Then I should see "Read the trail directions."

  @sl_import_i07
  Scenario Outline: I07 A newly imported course starts hidden, with native description and no dates or announcements
    Given the following config values are set as admin:
      | courseduration       | 2592000    | moodlecourse |
      | courseenddateenabled | <duration> | moodlecourse |
      | newsitems            | 5          | moodlecourse |
    And I log in as "admin"
    And I visit "/mod/smoothlingua/import.php?lang=<lang>"
    When I queue SmoothLingua fixture "trail.zip" as "new" through the upload form
    And I open the course choice for SmoothLingua import "new"
    And I choose SmoothLingua creation category "Imported trails"
    Then "html[lang='<lang>']" "css_element" should exist
    And the SmoothLingua new course field "fullname" should be "Shared import course"
    And the SmoothLingua new course field "visible" should be "0"
    When I fill the SmoothLingua new course names "Imported Trail" and "TRAILNEW"
    And I set SmoothLingua new course visibility to "<visible>"
    And I set the field "<summary>" to "<strong>Read before starting.</strong>"
    And I insert the SmoothLingua course summary attachment as "Route handout"
    And I press "<confirm>"
    And I run Moodle import tasks for "new" until course creation
    Then the imported Moodle course "TRAILNEW" has these saved values:
      | visible       | 0 |
      | visibleold    | 0 |
      | startdate     | 0 |
      | enddate       | 0 |
      | newsitems     | 0 |
      | announcements | 0 |
    And the following "blocks" exist:
      | blockname  | contextlevel | reference | pagetypepattern | defaultregion |
      | news_items | Course       | TRAILNEW  | course-view-*   | side-pre      |
    When I complete SmoothLingua import "new" through its layout forms
    And I open Moodle course "TRAILNEW" page for the import check
    Then I should see "Trail notebook"
    And "a[href*='/mod/forum/view.php']" "css_element" should not exist
    When I reload the page
    And I open Moodle course "TRAILNEW" settings for the import check
    Then "input[name='enddate[enabled]']:not(:checked)" "css_element" should exist
    And the imported Moodle course "TRAILNEW" has these saved values:
      | visible       | <visible> |
      | visibleold    | <visible> |
      | startdate     | 0         |
      | enddate       | 0         |
      | newsitems     | 0         |
      | announcements | 0         |
    And the native course summary for "TRAILNEW" keeps HTML and its file "summary.txt"
    When I open Moodle course "TRAILNEW" summary for the import check
    Then following "Route handout" should download a file that:
      | Contains text | Original course description attachment. |

    Examples:
      | lang | duration | visible | summary       | confirm                     |
      | en   | 1        | 1       | Course summary| Confirm course creation     |
      | ru   | 0        | 0       | Описание курса| Подтвердить создание курса  |

  @sl_import_i08
  Scenario Outline: I08 An existing course preserves native content and dates
    Given the following "courses" exist:
      | shortname | fullname      | format | startdate  | enddate    | newsitems | summary              | visible   |
      | EXISTING  | Existing path | topics | 2082758400 | 2085350400 | 5         | Existing description | <initial> |
    And the following "role capabilities" exist:
      | role     | moodle/course:visibility | moodle/course:viewhiddencourses |
      | importer | allow                    | allow                           |
    And the following "role assigns" exist:
      | user       | role            | contextlevel | reference |
      | <importer> | importpublisher | Course       | EXISTING  |
    And I log in as "<importer>"
    When I queue SmoothLingua fixture "trail.zip" as "existing" through the upload form
    And I open the course choice for SmoothLingua import "existing"
    And I select SmoothLingua target course "EXISTING"
    Then I should see "Existing path (EXISTING)"
    And the SmoothLingua existing course visibility is "keep"
    And "//form[@method='post' and .//input[@name='type' and @value='course']]//*[starts-with(@name, 'summary_editor')]" "xpath_element" should not exist
    When I set SmoothLingua existing course visibility to "<choice>"
    And I press "<confirm>"
    Then the imported Moodle course "EXISTING" has these saved values:
      | visible   | <initial> |
      | startdate | 2082758400 |
      | enddate   | 2085350400 |
      | newsitems | 5          |
      | summary   | Existing description |
    When I complete SmoothLingua import "existing" through its layout forms
    Then the imported Moodle course "EXISTING" has these saved values:
      | visible   | <final>   |
      | startdate | 2082758400 |
      | enddate   | 2085350400 |
      | newsitems | 5          |
      | summary   | Existing description |

    Examples:
      | importer | initial | choice | final | confirm           |
      | alice    | 1       | keep   | 1     | Confirm selection |
      | clara    | 0       | 1      | 1     | Подтвердить выбор |
      | alice    | 1       | 0      | 0     | Confirm selection |

  @sl_import_i09
  Scenario: I09 A taken shortname and a late conflict preserve the course description
    Given the following "role capabilities" exist:
      | role     | moodle/course:create |
      | importer | allow                |
    And I log in as "clara"
    When I queue SmoothLingua fixture "trail.zip" as "shortname conflict" through the upload form
    And I open the course choice for SmoothLingua import "shortname conflict"
    And I choose SmoothLingua creation category "Imported trails"
    And I fill the SmoothLingua new course names "Описание маршрута" and "MATCHA"
    And I set the field "Описание курса" to "<strong>Краткое описание.</strong>"
    And I insert the SmoothLingua course summary attachment as "Приложение"
    And I press "Подтвердить создание курса"
    Then the url should match "/mod/smoothlingua/import\.php"
    And the SmoothLingua new course field "fullname" should be "Описание маршрута"
    And I should see "MATCHA" in the "#fitem_id_shortname" "css_element"
    When I fill the SmoothLingua new course names "Описание маршрута" and "TAKENLATER"
    And I press "Подтвердить создание курса"
    And the following "courses" exist:
      | shortname  | fullname              | format |
      | TAKENLATER | Unrelated reservation | topics |
    And I open the course choice for SmoothLingua import "shortname conflict"
    Then the SmoothLingua new course field "fullname" should be "Описание маршрута"
    And the SmoothLingua new course field "shortname" should be "TAKENLATER"
    When I fill the SmoothLingua new course names "Описание маршрута" and "AVAILABLE"
    And I press "Подтвердить создание курса"
    And I complete SmoothLingua import "shortname conflict" through its layout forms
    Then I should see "Завершён"
    And SmoothLingua import "shortname conflict" should target "AVAILABLE"
    And the imported Moodle course "TAKENLATER" has these saved values:
      | fullname | Unrelated reservation |
    And the imported Moodle course "AVAILABLE" has these saved values:
      | fullname | Описание маршрута |
    And the native course summary for "AVAILABLE" keeps HTML and its file "summary.txt"

  @sl_import_i10
  Scenario Outline: I10 Visibility authorization is checked when selecting and when publishing
    Given the following "role capabilities" exist:
      | role     | moodle/course:visibility |
      | importer | <right>                  |
    And the following "role assigns" exist:
      | user  | role            | contextlevel | reference |
      | alice | importpublisher | Course       | MATCHA    |
    And I log in as "alice"
    When I queue SmoothLingua fixture "trail.zip" as "visibility" through the upload form
    And I open the course choice for SmoothLingua import "visibility"
    And I select SmoothLingua target course "MATCHA"
    Then the SmoothLingua existing course visibility is "keep"
    When I exercise SmoothLingua visibility "<case>" for import "visibility"
    Then the imported Moodle course "MATCHA" has these saved values:
      | visible | 1 |

    Examples:
      | right   | case                |
      | prevent | unavailable         |
      | allow   | revoked after choice|

  @sl_import_i11 @behat_email
  Scenario Outline: I11 Moodle and Mailpit deliver each import event once to its site administrator in the recipient language
    Given an email catcher server is configured
    And the following config values are set as admin:
      | message_provider_mod_smoothlingua_importnotification_enabled | popup,email | message |
    And I log in as "admin"
    And I navigate to "Messaging > Notification settings" in site administration
    And I set the field "email" to "1"
    And I press "Save changes"
    And the field "email" matches value "1"
    And I add "clara" to the Moodle site administrators for the import check
    And I log out
    And I empty the email inbox
    And SmoothLingua recipient "<author>" uses language "<authorlang>"
    And SmoothLingua recipient "<other>" uses language "<otherlang>"
    And I log in as "<author>"
    When I queue SmoothLingua fixture "trail.zip" as "successful notification" through the upload form
    And I run the scheduled task "\mod_smoothlingua\task\dispatch_import_notices"
    Then import "successful notification" sent 0 Moodle notifications titled "<choice>" to "<author>"
    And user "<author>" should have "0" emails
    And user "<other>" should have "0" emails
    When I run Moodle import tasks for "successful notification" until target choice
    And I reload the page
    Then import "successful notification" sent 0 Moodle notifications titled "<choice>" to "<author>"
    And user "<author>" should have "0" emails
    When I run the scheduled task "\mod_smoothlingua\task\dispatch_import_notices"
    Then import "successful notification" sent 1 Moodle notifications titled "<choice>" to "<author>"
    And import "successful notification" sent 0 Moodle notifications titled "<choice>" to "<other>"
    And user "<author>" should have "1" emails
    And user "<other>" should have "0" emails
    And the "<authorlang>" import email to "<author>" titled "<choice>" for "successful notification" includes "<targetaction>" and course "none"
    When I press "<pause>"
    And I run the scheduled task "\mod_smoothlingua\task\dispatch_import_notices"
    And I press "<resume>"
    And I run Moodle import tasks for "successful notification" until target choice
    And I run the scheduled task "\mod_smoothlingua\task\dispatch_import_notices"
    And I reload the page
    Then import "successful notification" sent 1 Moodle notifications titled "<choice>" to "<author>"
    And user "<author>" should have "1" emails
    When I choose existing course "MATCHA" with visibility "keep" for SmoothLingua import "successful notification"
    And I run Moodle import tasks for "successful notification" until layout choice
    Then import "successful notification" sent 1 Moodle notifications titled "<choice>" to "<author>"
    And user "<author>" should have "1" emails
    When I run the scheduled task "\mod_smoothlingua\task\dispatch_import_notices"
    Then import "successful notification" sent 2 Moodle notifications titled "<choice>" to "<author>"
    And user "<author>" should have "2" emails
    And the "<authorlang>" import email to "<author>" titled "<choice>" for "successful notification" includes "<rootaction>" and course "MATCHA"
    When I complete SmoothLingua import "successful notification" through its layout forms
    Then import "successful notification" sent 0 Moodle notifications titled "<done>" to "<author>"
    And user "<author>" should have "2" emails
    When I run the scheduled task "\mod_smoothlingua\task\dispatch_import_notices"
    And I run the scheduled task "\mod_smoothlingua\task\dispatch_import_notices"
    Then import "successful notification" sent 1 Moodle notifications titled "<done>" to "<author>"
    And import "successful notification" sent 0 Moodle notifications titled "<done>" to "<other>"
    And user "<author>" should have "3" emails
    And user "<other>" should have "0" emails
    And the "<authorlang>" import email to "<author>" titled "<done>" for "successful notification" includes "<successbody>" and course "MATCHA"
    When I open the notification popover
    And I follow the SmoothLingua import popup "<done>" for "successful notification"
    Then the SmoothLingua report identifies package "successful notification"
    When I log out
    And I log in as "<other>"
    And I queue SmoothLingua fixture "trail.zip" as "failed notification" through the upload form
    And I run Moodle import tasks for "failed notification" until target choice
    And I run the scheduled task "\mod_smoothlingua\task\dispatch_import_notices"
    Then import "failed notification" sent 1 Moodle notifications titled "<otherchoice>" to "<other>"
    And import "failed notification" sent 0 Moodle notifications titled "<otherchoice>" to "<author>"
    And user "<other>" should have "1" emails
    And the "<otherlang>" import email to "<other>" titled "<otherchoice>" for "failed notification" includes "<othertarget>" and course "none"
    When I choose existing course "MATCHA" with visibility "keep" for SmoothLingua import "failed notification"
    And I run Moodle import tasks for "failed notification" until failure
    And I reload the page
    Then I should see "revisionmismatch"
    And import "failed notification" sent 0 Moodle notifications titled "<error>" to "<other>"
    And user "<other>" should have "1" emails
    When I run the scheduled task "\mod_smoothlingua\task\dispatch_import_notices"
    And I run the scheduled task "\mod_smoothlingua\task\dispatch_import_notices"
    Then import "failed notification" sent 1 Moodle notifications titled "<error>" to "<other>"
    And import "failed notification" sent 0 Moodle notifications titled "<error>" to "<author>"
    And user "<author>" should have "3" emails
    And user "<other>" should have "2" emails
    And user "alice" should have "0" emails
    And the "<otherlang>" import email to "<other>" titled "<error>" for "failed notification" includes "<erroraction>" and course "MATCHA"
    When I open the notification popover
    And I follow the SmoothLingua import popup "<error>" for "failed notification"
    Then the SmoothLingua report identifies package "failed notification"
    And I should see "revisionmismatch"

    Examples:
      | author | authorlang | other | otherlang | choice                        | otherchoice                   | done             | error          | pause                 | resume              | targetaction                                   | othertarget                                    | rootaction                                          | successbody                     | erroraction                                                               |
      | admin  | en         | clara | ru        | Import needs your decision    | Для импорта требуется решение | Import completed | Ошибка импорта | Pause import          | Resume import       | Choose an existing course or create a new one. | Выберите существующий курс или создайте новый. | Choose the root section for the imported lessons.   | The course import has completed. | Импорт завершился ошибкой. Откройте задачу, чтобы узнать причину.           |
      | clara  | ru         | admin | en        | Для импорта требуется решение | Import needs your decision    | Импорт завершён  | Import error   | Приостановить импорт  | Возобновить импорт  | Выберите существующий курс или создайте новый. | Choose an existing course or create a new one. | Выберите корневой раздел для импортируемых уроков. | Импорт курса завершён.          | Import failed. Open the task to review the error.                        |

  @sl_import_i12
  Scenario Outline: I12 Cleanup confirmation cancels or removes only the chosen job's journal
    Given the following "role assigns" exist:
      | user  | role            | contextlevel | reference |
      | alice | importpublisher | Course       | MATCHB    |
      | clara | importpublisher | Course       | MATCHB    |
    And I log in as "<operator>"
    When I prepare SmoothLingua cleanup example "<state>" as "removable"
    And I visit "/mod/smoothlingua/imports.php"
    And I open SmoothLingua registry cleanup confirmation for "removable"
    Then the url should match "/mod/smoothlingua/imports\.php\?.*action=confirmcleanup"
    And I should see "<archive>"
    And I should see "<preserved>"
    And I remember the SmoothLingua cleanup POST form as "delete"
    When I press "<cancel>"
    Then the url should match "/mod/smoothlingua/imports\.php(\?page=0)?$"
    And I should see "<status>" in the table row containing "<archive>"
    When I open SmoothLingua registry cleanup confirmation for "removable"
    And I press "<confirm>"
    Then I should see "<requested>" in the table row containing "<archive>"
    When I run Moodle import tasks for "removable" until history purge
    And I run the scheduled task "\mod_smoothlingua\task\recover_imports"
    And I run all adhoc tasks
    And I reload the page
    Then I should not see "<archive>"
    And SmoothLingua package "removable" has no stored import history or ZIP records
    And the SmoothLingua report for package "removable" should deny access without exposing the package
    And the published Moodle lesson and its file survive SmoothLingua cleanup example "<state>"

    Examples:
      | operator | state  | archive              | status               | cancel | confirm        | requested                 | preserved |
      | admin    | done   | trail  notes.zip     | Completed            | Cancel | Delete record  | Removal requested         | Moodle will keep the course, published lessons and learner results. |
      | clara    | failed | invalid-manifest.zip | Завершился с ошибкой | Отмена | Удалить запись | Запрошено удаление записи | Курс, опубликованные уроки и результаты учащихся сохранятся в Moodle. |
      | alice    | paused | trail  notes.zip     | Paused               | Cancel | Delete record  | Removal requested         | Moodle will keep the course, published lessons and learner results. |

  @sl_import_i13
  Scenario: I13 A stale cleanup confirmation cannot remove an active job
    Given I log in as "alice"
    And I queue SmoothLingua fixture "trail.zip" as "active" through the upload form
    Then "Delete import record" "button" should not exist
    When I press "Pause import"
    And I press "Delete import record"
    And I remember the SmoothLingua cleanup POST form as "stale"
    And I send remembered SmoothLingua form "stale" with GET for "active" without changing the job
    And I send remembered SmoothLingua form "stale" with no confirmation for "active" without changing the job
    And I send remembered SmoothLingua form "stale" with missing sesskey for "active" without changing the job
    And I press "Cancel"
    And I press "Resume import"
    Then "Delete import record" "button" should not exist
    When I send remembered SmoothLingua form "stale" with stale confirmation for "active" without changing the job
    And I run Moodle import tasks for "active" until target choice
    And I reload the page
    Then I should see "Awaiting a selection"
    And "Delete import record" "button" should not exist

  @sl_import_i14
  Scenario: I14 A blocked removal sends one notification and succeeds after the resource is restored
    Given I log in as "clara"
    And I queue SmoothLingua fixture "trail.zip" as "blocked cleanup" through the upload form
    And I run Moodle import tasks for "blocked cleanup" until target choice
    And I reload the page
    And I press "Приостановить импорт"
    And the working directory for SmoothLingua package "blocked cleanup" is temporarily obstructed
    When I press "Удалить запись импорта"
    And I press "Удалить запись"
    And I run Moodle import tasks for "blocked cleanup" until removal blocked
    And I run the scheduled task "\mod_smoothlingua\task\dispatch_import_notices"
    And I run the scheduled task "\mod_smoothlingua\task\dispatch_import_notices"
    Then import "blocked cleanup" sent 1 Moodle notifications titled "Ошибка импорта" to "clara"
    When I reload the page
    Then I should see "Удаление заблокировано" in the table row containing "trail.zip"
    When I click on "Просмотр отчета" "link" in the "trail.zip" "table_row"
    Then I should see "Диагностика очистки"
    When the working directory for SmoothLingua package "blocked cleanup" is restored
    And I visit "/mod/smoothlingua/imports.php"
    And I click on "Повторить удаление" "link" in the "trail.zip" "table_row"
    And I press "Удалить запись"
    And I run Moodle import tasks for "blocked cleanup" until history purge
    And I run the scheduled task "\mod_smoothlingua\task\recover_imports"
    And I reload the page
    Then I should not see "trail.zip"
    And SmoothLingua package "blocked cleanup" has no stored import history or ZIP records

  @sl_import_z01 @smoothlingua_original_archives
  Scenario Outline: Z01 Each original ZIP produces a playable lesson with its original assets
    Given I log in as "admin"
    And I visit "/mod/smoothlingua/import.php"
    When I attach original SmoothLingua package "<archive>" with SHA-256 "<sha256>"
    And I press "Queue import"
    Then I remember the accepted SmoothLingua import as "original"
    And the SmoothLingua report identifies package "original"
    When I choose existing course "MATCHA" with visibility "keep" for SmoothLingua import "original"
    And I complete SmoothLingua import "original" through its layout forms
    Then I should see "Completed"
    And publication of entry "<entry>" in SmoothLingua import "original" is remembered as "original media"
    When I log out
    And I log in as "learner"
    And I open Moodle course "MATCHA" page for the import check
    And I follow "<lesson>"
    Then I should see "<lesson>" in the "h1" "css_element"
    When I open page "<page>" in remembered SmoothLingua publication "original media"
    Then I should see "<heading>" in the "h3[id^=smoothlingua-page-title-]" "css_element"
    When I open SmoothLingua work "<work>"
    Then I verify SmoothLingua original "<kind>" material "<node>" with track "<track>"
    And I verify extra SmoothLingua original checks for "<package>" in import "original"

    Examples:
      | package | archive                           | sha256                                                           | entry     | lesson                | page      | heading                                | work      | kind  | node      | track                                          |
      | test    | Test unit.zip                     | 52d3a1932302a748ede21c05e5c5202f65008bb2b27d1a2efc08d57660bdf024 | l001.json | 1A NICE TO MEET YOU    | i3xw-p003 | 2 GRAMMAR: Verb be (singular): I and you | i3xw-n020 | audio | i3xw-n021 | none                                           |
      | unit2   | Cambridge Empower A1 - Unit 2.zip  | 14fd926cd818a2af25b5a1ce45cd3d01deef2982115e21635cfabb48afe41724 | l002.json | 2A IT'S A BIG CITY     | u751-p001 | 1 Listening                             | u751-n001 | audio | u751-n002 | Empower Starter Class Audio Track 02.01.vtt     |
      | unit10  | Cambridge Empower A1 - Unit 10.zip | 7a634b3ebe36b2434a54d5b74b7b0f91329a506e9a7d990a6b384d569fbd0313 | l001.json | DOCUMENTARY VIDEO     | c1zx-p002 | 2 While you watch                       | c1zx-n011 | video | c1zx-n012 | Empower Starter Documentary Video Unit 10.vtt  |

  @sl_import_x01 @mod_smoothlingua_speaking
  Scenario: X01 The same imported lesson supports study, review, export, a meeting, replacement and cleanup
    Given the following "users" exist:
      | username | firstname | lastname | lang | timezone |
      | partner  | Ben       | Walker   | en   | UTC      |
      | peerone  | Cara      | Walker   | en   | UTC      |
      | peertwo  | Dana      | Walker   | en   | UTC      |
      | teacher  | Ellen     | Walker   | en   | UTC      |
      | outsider | Finn      | Walker   | en   | UTC      |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | partner  | MATCHA | student        |
      | peerone  | MATCHA | student        |
      | peertwo  | MATCHA | student        |
      | teacher  | MATCHA | editingteacher |
    And the following "groups" exist:
      | idnumber  | name        | course |
      | walkpair  | Trail pair  | MATCHA |
      | walkpeer1 | Trail peer 1| MATCHA |
      | walkpeer2 | Trail peer 2| MATCHA |
    And the following "group members" exist:
      | user    | group     |
      | learner | walkpair  |
      | partner | walkpair  |
      | learner | walkpeer1 |
      | peerone | walkpeer1 |
      | learner | walkpeer2 |
      | peertwo | walkpeer2 |
    And the following config values are set as admin:
      | message_provider_mod_smoothlingua_peerreviewcompleted_enabled    | popup | message |
      | message_provider_mod_smoothlingua_teacherreviewcompleted_enabled | popup | message |
      | message_provider_mod_smoothlingua_meetingnotification_enabled     | popup | message |
      | enabled_stores                                                  | logstore_standard | tool_log          |
      | buffersize                                                      | 1                 | logstore_standard |
    And I log in as "admin"
    When I queue SmoothLingua fixture "walkthrough.zip" as "walk first" through the upload form
    And I choose existing course "MATCHA" with visibility "keep" for SmoothLingua import "walk first"
    And I complete SmoothLingua import "walk first" through its layout forms
    Then publication of entry "l001.json" in SmoothLingua import "walk first" is remembered as "walk main"
    When I queue SmoothLingua fixture "walkthrough.zip" as "walk second" through the upload form
    And I choose existing course "MATCHB" with visibility "keep" for SmoothLingua import "walk second"
    And I complete SmoothLingua import "walk second" through its layout forms
    Then publication of entry "l001.json" in SmoothLingua import "walk second" is remembered as "walk independent"
    And SmoothLingua publications "walk main" and "walk independent" have independent identities
    When I queue SmoothLingua fixture "walkthrough.zip" as "walk created" through the upload form
    And I open the course choice for SmoothLingua import "walk created"
    And I choose SmoothLingua creation category "Imported trails"
    And I fill the SmoothLingua new course names "Third trail" and "WALKTHIRD"
    And I press "Confirm course creation"
    And I complete SmoothLingua import "walk created" through its layout forms
    Then publication of entry "l001.json" in SmoothLingua import "walk created" is remembered as "walk third"
    And SmoothLingua publications "walk main" and "walk third" have independent identities
    When I open Moodle course "MATCHA" page for the import check
    Then I should see "Trail notebook"
    And I should see "0 & <Trail>"
    When I log out
    And I log in as "teacher"
    And I open SmoothLingua review settings for "MATCHA"
    And I save SmoothLingua review settings with peer "1" and teacher "1"
    And I open the SmoothLingua "peer" assignments page for "MATCHA"
    And I use "Add" for SmoothLingua peer group "Trail peer 1"
    And I use "Add" for SmoothLingua peer group "Trail peer 2"
    And I open settings of remembered SmoothLingua publication "walk main"
    And I expand all fieldsets
    And I set the field "Group mode" to "Visible groups"
    And I press "Save and return to course"
    And I open the SmoothLingua "speech" assignments page for "MATCHA"
    And I set the field "Select Describe the trail aloud" to "1"
    And I preview SmoothLingua "Replace groups" in "Pair" mode for "Trail pair"
    And I press "Apply changes"
    And I log out
    And I log in as "learner"
    And I visit "/user/preferences.php?lang=ru"
    Then "html[lang='ru']" "css_element" should exist
    When I follow "Настройки встреч по умолчанию"
    And I set the field "Часы начала" to "12"
    And I set the field "Минуты начала" to "15"
    And I set the field "Длительность встречи (мин)" to "45"
    And I press "Сохранить"
    And I visit "/user/preferences.php?lang=en"
    And I choose the Moodle answer editor "TinyMCE"
    And I follow "Lesson player settings"
    And I set the field "Lesson navigation mode" to "Contents"
    And I press "Save changes"
    And I open remembered SmoothLingua publication "walk main"
    Then the SmoothLingua navigation mode should be "contents"
    When I follow the SmoothLingua footer "next"
    Then I should see "Follow-up" in the "h3[id^=smoothlingua-page-title-]" "css_element"
    When I visit "/mod/smoothlingua/preferences.php?section=player"
    And I set the field "Lesson navigation mode" to "Navigation panel"
    And I press "Save changes"
    And I open page "follow-up" in remembered SmoothLingua publication "walk main"
    Then the SmoothLingua navigation mode should be "panel"
    And I should see "Follow-up" in the "h3[id^=smoothlingua-page-title-]" "css_element"
    When I follow the SmoothLingua footer "previous"
    And I open the SmoothLingua material for node "trail-audio"
    Then node "trail-audio" should have one ready Moodle Video.js "audio" with its stock play, seek, volume and subtitle controls
    When I start playback using the stock player on SmoothLingua node "trail-audio"
    And I select the attached subtitles using the stock Video.js menu on SmoothLingua node "trail-audio"
    Then the selected track of SmoothLingua node "trail-audio" should load its published VTT and display "Follow the trail." at 3 seconds
    When I open SmoothLingua work "intermediate-owner"
    And I enter "willow" in input "1" of SmoothLingua node "middle-1"
    And I enter "cedar" in input "1" of SmoothLingua node "middle-2"
    And I enter "cedar" in input "1" of SmoothLingua node "middle-3"
    And I enter "cedar" in input "1" of SmoothLingua node "middle-4"
    And I activate "Done step" in SmoothLingua work "intermediate-first"
    Then SmoothLingua work "intermediate-first" should show the score "3 of 4 correct (75.00%)"
    And SmoothLingua node "intermediate-second" should be hidden
    When I activate "Next step" in SmoothLingua work "intermediate-first"
    Then SmoothLingua step "intermediate-second" should own the focus
    And "Done step" should be available in SmoothLingua work "intermediate-second"
    When I enter "cedar" in input "1" of SmoothLingua node "next-input"
    And I activate "Done step" in SmoothLingua work "intermediate-second"
    And I open SmoothLingua work "journal"
    And I write a formatted SmoothLingua answer in node "journal-input"
    And I remember the current SmoothLingua statistics frame
    And I submit the SmoothLingua editor work "journal" using "submit"
    Then SmoothLingua node "journal-input" should render the accepted "TinyMCE" answer
    And the SmoothLingua statistics frame should keep the same document and navigation key
    And I remember the current SmoothLingua statistics as "walk after journal"
    When I reload the page
    Then the current SmoothLingua statistics should match "walk after journal"
    When I open SmoothLingua work "journal"
    Then SmoothLingua node "journal-input" should render the accepted "TinyMCE" answer
    When I open the latest SmoothLingua answer history for "journal"
    Then the SmoothLingua history should render the "TinyMCE" answer
    When I open remembered SmoothLingua publication "walk main"
    And I open SmoothLingua work "manual-report"
    And I enter "The marked trail starts beside a cedar." in input "1" of SmoothLingua node "manual-report-input"
    And I activate "Done" in SmoothLingua work "manual-report"
    Then SmoothLingua input "1" of "manual-report-input" should be read-only with value "The marked trail starts beside a cedar."
    When I run all adhoc tasks
    And I open the player speaking chat for "trail-speaking"
    Then speaking "Done" should be unavailable
    When I submit SmoothLingua speaking evidence "text" named "The marked trail starts beside a cedar."
    Then the speaking history should contain "The marked trail starts beside a cedar." once
    And the speaking page should show "Describe the trail aloud" as a saved joint chat
    And speaking "Done" should be available
    When I remember the speaking address as "walk joint chat"
    And I return to the speaking player tab
    And I close all opened windows
    And I log out
    And I log in as "peerone"
    And I open the SmoothLingua peer queue for "MATCHA"
    And I follow "Open review for Manual report"
    And I set the field "Comment (optional)" to "Peer found the trail clear."
    And I press "Confirm review"
    Then I should see "Review confirmed."
    When I run the scheduled task "\mod_smoothlingua\task\dispatch_review_notices"
    And I log out
    And I log in as "learner"
    Then Moodle should show 0 notifications with subject "Peer review completed"
    When I log out
    And I log in as "peertwo"
    And I open the SmoothLingua peer queue for "MATCHA"
    And I remember the SmoothLingua queue link for "Manual report" as "walk manual peer"
    And I save the author result for SmoothLingua review "walk manual peer" as "walk manual result"
    And I follow "Open review for Manual report"
    And I set the field "Comment (optional)" to "The location is precise."
    And I press "Confirm review"
    And I run the scheduled task "\mod_smoothlingua\task\dispatch_review_notices"
    And I log out
    And I log in as "learner"
    Then Moodle should show 1 notifications with subject "Peer review completed"
    When I follow the SmoothLingua popup notification "Peer review completed" for result "walk manual result"
    Then SmoothLingua review stage "Peer review" shows "Reviewed"
    And SmoothLingua review stage "Teacher review" shows "Pending"
    When I open the author history from SmoothLingua result "walk manual result"
    Then I should see "The marked trail starts beside a cedar."
    When I log out
    And I log in as "teacher"
    And I open the SmoothLingua teacher queue for "MATCHA"
    And I follow "Open review for Manual report"
    And I remember the current SmoothLingua review address as "walk teacher review"
    And I set the field "Comment (optional)" to "Trail report accepted."
    And I press "Confirm review"
    And I run the scheduled task "\mod_smoothlingua\task\dispatch_review_notices"
    And I run the scheduled task "\mod_smoothlingua\task\dispatch_review_notices"
    When I start a separate speaking session "walk outsider" as "outsider" for "Finn Walker"
    Then the SmoothLingua review address "walk teacher review" should deny access without exposing "The marked trail starts beside a cedar.,Trail report accepted."
    When I switch to speaking session "original" for "Ellen Walker"
    And I log out
    And I log in as "learner"
    Then Moodle should show 1 notifications with subject "Teacher review completed"
    When I follow the SmoothLingua popup notification "Teacher review completed" for result "walk manual result"
    Then SmoothLingua review stage "Peer review" shows "Reviewed"
    And SmoothLingua review stage "Teacher review" shows "Reviewed"
    When I open the author history from SmoothLingua result "walk manual result"
    Then I should see "The marked trail starts beside a cedar."
    When I open remembered SmoothLingua publication "walk main"
    And I open SmoothLingua work "manual-report"
    And I observe SmoothLingua answer exports as "learner"
    And I copy the SmoothLingua "task" export of "manual-report" as "walk task export"
    And I copy the SmoothLingua "lesson" export of "manual-report" as "walk lesson export"
    And I open the copied SmoothLingua export "walk task export"
    Then the SmoothLingua export should download exactly these UTF-8 bytes:
      """
      Trail Topics → Trail notebook → Trail practice → Manual report
      Manual report response: The marked trail starts beside a cedar.
      """
    When I open the copied SmoothLingua export "walk lesson export"
    Then the SmoothLingua export should download exactly these UTF-8 bytes:
      """
      Trail Topics → Trail notebook → Trail practice → Find the trail
      Name one tree.:

      Trail Topics → Trail notebook → Trail practice → Intermediate
      Middle 1: willow
      Middle 2: cedar
      Middle 3: cedar
      Middle 4: cedar
      Next prompt: cedar

      Trail Topics → Trail notebook → Trail practice → Single
      1:

      Trail Topics → Trail notebook → Trail practice → Multiple
      1:

      Trail Topics → Trail notebook → Trail practice → Matching
      North:
      South:
      East:

      Trail Topics → Trail notebook → Trail practice → Journal
      1: Первая строка <_& "цитата"

      Second paragraph

      ~TAB~* List item

      Trail Topics → Trail notebook → Trail practice → Named groups
      2:
      1:

      Trail Topics → Trail notebook → Trail practice → Manual report
      Manual report response: The marked trail starts beside a cedar.

      Trail Topics → Trail notebook → Trail practice → Grove notes
      Grove question:

      Trail Topics → Trail notebook → Trail practice → Brook notes
      Brook question:
      """
    When I open remembered SmoothLingua publication "walk main"
    And I open the meeting planner from player card "trail-speaking"
    And I fill the meeting interval 7 days from today at "12:15" for 45 minutes
    And I press "Propose a time"
    And I remember the meeting address as "walk meeting"
    And I remember the current meeting proposal as "walk proposal"
    And I run the scheduled task "\mod_smoothlingua\task\dispatch_meeting_notices"
    And I run all adhoc tasks
    And I log out
    And I log in as "partner"
    Then Moodle should show 1 notifications with subject "Meeting time proposed"
    When I remember the plain text acceptance link in "Meeting time proposed" for "partner"
    And I open the saved meeting notification link
    And I press "Accept time"
    Then I should see "Confirmed" in the "[data-meeting-current]" "css_element"
    And the current meeting proposal should match "walk proposal"
    And the current meeting interval should be 7 days from today at "12:15" for 45 minutes
    When I run the scheduled task "\mod_smoothlingua\task\dispatch_meeting_notices"
    And I run all adhoc tasks
    And I run the scheduled task "\mod_smoothlingua\task\dispatch_meeting_notices"
    And I run all adhoc tasks
    Then Moodle should show 1 notifications with subject "Meeting time confirmed"
    When I open the Moodle calendar day 7 days from today
    Then the calendar day should show 1 SmoothLingua meeting events
    And I should see "SmoothLingua meeting" in the "[data-event-component='mod_smoothlingua']" "css_element"
    And "Meeting details" "link" should exist in the "[data-event-component='mod_smoothlingua']" "css_element"
    And the Moodle calendar should show "Open lesson" opening lesson "Trail notebook" in "MATCHA"
    When I click on "Open lesson" "link" in the "[data-event-component='mod_smoothlingua']" "css_element"
    Then the Moodle calendar lesson address should open lesson "Trail notebook" in "MATCHA"
    And I should see "Describe the trail aloud" in the "[data-sl-node-source='trail-speaking']" "css_element"
    When I open the player speaking chat for "trail-speaking"
    Then the speaking address should match "walk joint chat"
    And the speaking history should contain "The marked trail starts beside a cedar." once
    And speaking "Done" should be unavailable
    When I submit SmoothLingua speaking evidence "text" named "Turn right after crossing the stream."
    Then the speaking history should contain the exact message "Turn right after crossing the stream." from "Ben Walker" once
    When I press speaking "Done"
    Then the speaking status should show "Speaking work submitted."
    When I return to the speaking player tab
    And I reload the page
    Then the player speaking row for "trail-speaking" should show "Submitted"
    When I log out
    And I log in as "learner"
    Then Moodle should show 1 notifications with subject "Meeting time confirmed"
    When I visit the remembered meeting address "walk meeting"
    Then I should see "Confirmed" in the "[data-meeting-current]" "css_element"
    And the current meeting proposal should match "walk proposal"
    And the current meeting interval should be 7 days from today at "12:15" for 45 minutes
    When I open the Moodle calendar day 7 days from today
    Then the calendar day should show 1 SmoothLingua meeting events
    And I should see "SmoothLingua meeting" in the "[data-event-component='mod_smoothlingua']" "css_element"
    And "Meeting details" "link" should exist in the "[data-event-component='mod_smoothlingua']" "css_element"
    And the Moodle calendar should show "Open lesson" opening lesson "Trail notebook" in "MATCHA"
    When I click on "Open lesson" "link" in the "[data-event-component='mod_smoothlingua']" "css_element"
    Then the Moodle calendar lesson address should open lesson "Trail notebook" in "MATCHA"
    And I should see "Describe the trail aloud" in the "[data-sl-node-source='trail-speaking']" "css_element"
    When I open the player speaking chat for "trail-speaking"
    Then the speaking address should match "walk joint chat"
    And the speaking history should show these texts once in order "The marked trail starts beside a cedar.|Turn right after crossing the stream."
    And speaking "Done" should be available
    When I press speaking "Done"
    Then the speaking status should show "Speaking work submitted."
    When I return to the speaking player tab
    And I reload the page
    Then the player speaking row for "trail-speaking" should show "Submitted"
    When I open remembered SmoothLingua publication "walk independent"
    Then I should see "Read the trail directions."
    When I start a separate speaking session "walk final admin" as "admin" for "Admin User"
    And I queue SmoothLingua fixture "walkthrough-revision.zip" as "walk replacement" through the upload form
    And I choose existing course "MATCHA" with visibility "keep" for SmoothLingua import "walk replacement"
    And I complete SmoothLingua import "walk replacement" through its layout forms
    Then publication of entry "l001.json" in SmoothLingua import "walk replacement" is remembered as "walk revised"
    And SmoothLingua publication "walk revised" replaces the revision of "walk main" in place
    When I queue SmoothLingua fixture "invalid-manifest.zip" as "walk failure" through the upload form
    And I run Moodle import tasks for "walk failure" until failure
    And I remove completed SmoothLingua import "walk failure" from the registry
    And I remove completed SmoothLingua import "walk replacement" from the registry
    Then SmoothLingua package "walk failure" has no stored import history or ZIP records
    And SmoothLingua package "walk replacement" has no stored import history or ZIP records
    When I switch to speaking session "original" for "Alex Walker"
    And I open remembered SmoothLingua publication "walk main"
    Then I should see "Read the revised trail directions."
    When I focus the Moodle action menu for SmoothLingua node "handout"
    And I press the enter key
    Then following "Download media" in the ".dropdown-menu.show" "css_element" should download a file that:
      | Contains text | Original guide text. |
    When I open remembered SmoothLingua publication "walk independent"
    Then I should see "Read the trail directions."

  @sl_import_registry_regression
  Scenario: The overview links to distinct reports across owners and statuses
    Given the following "courses" exist:
      | shortname | fullname       |
      | NORTH     | Northern Study |
      | SOUTH     | Southern Study |
    And the following SmoothLingua import summaries exist:
      | package            | owner | course | phase      | status         | target | diagnostic          |
      | <queued>.zip       | alice | NORTH  | checking   | queued         |        |                     |
      | running.zip        | alice | NORTH  | preparing  | running        |        |                     |
      | retrying.zip       | bob   | SOUTH  | preparing  | retrying       |        |                     |
      | selection.zip      | bob   | SOUTH  | planning   | awaitingchoice |        |                     |
      | paused.zip         | bob   | SOUTH  | preparing  | paused         |        |                     |
      | completed.zip      | alice | NORTH  | cleaning   | done           | done   |                     |
      | failed.zip         | alice | NORTH  | cleaning   | failed         | failed |                     |
      | cleanup-queued.zip | alice | NORTH  | cleaning   | queued         | purged |                     |
      | cleanup-held.zip   | bob   | SOUTH  | cleaning   | cleanupblocked | purged | importpurgeconflict |
    And I log in as "admin"
    When I visit "/mod/smoothlingua/imports.php"
    Then I should see "5" node occurrences of type "th" in the "#region-main table thead" "css_element"
    And I should see "Uploaded" in the "#region-main table thead" "css_element"
    And I should see "9" node occurrences of type "tr" in the "#region-main table tbody" "css_element"
    And "#region-main table tbody td:first-child a" "css_element" should not exist
    And the following should exist in the "generaltable" table:
      | Package file       | Course         | Status                      | Actions     |
      | <queued>.zip       | Northern Study | Queued                      | View report |
      | running.zip        | Northern Study | Running                     | View report |
      | retrying.zip       | Southern Study | Waiting to retry            | View report |
      | selection.zip      | Southern Study | Awaiting a selection        | View report |
      | paused.zip         | Southern Study | Paused                      | View report |
      | completed.zip      | Northern Study | Completed                   | View report |
      | failed.zip         | Northern Study | Failed                      | View report |
      | cleanup-queued.zip | Northern Study | Removal requested | View report |
      | cleanup-held.zip   | Southern Study | Removal blocked   | View report |
    When I click on "View report" "link" in the "<queued>.zip" "table_row"
    Then the SmoothLingua report identifies package "<queued>.zip"
    And I should see "Northern Study"
    And I should see "Add lessons"
    And I should see "Checking the package"
    And I should see "Uploaded"
    And I should see "Last updated"
    And I should see "Lessons prepared: 0 of 0. Lessons published: 0 of 0."
    And I should see "Import steps completed: 0 of 0."
    When I follow "Back to import tasks"
    And I click on "View report" "link" in the "cleanup-held.zip" "table_row"
    Then the SmoothLingua report identifies package "cleanup-held.zip"
    And I should see "Southern Study"
    And I should see "Removal blocked" in the "//dt[.='Status']/following-sibling::dd[1]" "xpath_element"
    And I should see "Cleanup diagnostic"
    And I should see "Protected files, linked records or unverified ownership prevented removal of the import history."
    When I follow "Back to import tasks"
    Then the url should match "/mod/smoothlingua/imports\.php$"
