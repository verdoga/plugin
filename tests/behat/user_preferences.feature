@mod @mod_smoothlingua
Feature: Keep personal SmoothLingua preferences in the Moodle profile

  @javascript @sl_p01
  Scenario Outline: P01 Both settings forms are available before enrolment and belong to their owner
    Given the following "users" exist:
      | username | firstname | lastname | email             | lang       |
      | robin    | Robin     | Reed     | robin@example.com | <language> |
      | wren     | Wren      | Wood     | wren@example.com  | <language> |
    And the following config values are set as admin:
      | texteditors | tiny,textarea |
    And I log in as "robin"
    When I follow "<preferences>" in the user menu
    Then the url should match "/user/preferences[.]php"
    And "html[lang='<language>']" "css_element" should exist
    And "//ul[preceding-sibling::h3[normalize-space(.)='<account>'] and count(.//a[contains(@href,'/mod/smoothlingua/')])=2 and .//a[contains(@href,'/mod/smoothlingua/preferences.php?section=meeting') and normalize-space(.)='<meeting>'] and .//a[contains(@href,'/mod/smoothlingua/preferences.php?section=player') and normalize-space(.)='<player>'] and .//a[contains(@href,'/user/editor.php') and normalize-space(.)='<editor>']]" "xpath_element" should exist
    And "//*[@role='main' and count(.//a[contains(@href,'/mod/smoothlingua/')])=2]" "xpath_element" should exist
    When I follow "<meeting>"
    Then the url should match "/mod/smoothlingua/preferences[.]php[?]section=meeting$"
    And "//h1[normalize-space(.)='<meeting>']" "xpath_element" should exist
    And "form.mform[method='post'] input[name='sesskey']" "css_element" should exist
    And ".mform [name='userid']" "css_element" should not exist
    And "//label[normalize-space(.)='<hour>' and @for=//input[@name='hour']/@id]" "xpath_element" should exist
    And "//label[normalize-space(.)='<minute>' and @for=//input[@name='minute']/@id]" "xpath_element" should exist
    And "//label[normalize-space(.)='<duration>' and @for=//input[@name='durationmins']/@id]" "xpath_element" should exist
    And the following fields match these values:
      | <hour>     |  |
      | <minute>   |  |
      | <duration> |  |
    When I set the following fields to these values:
      | <hour>     | 08 |
      | <minute>   | 05 |
      | <duration> | 45 |
    And I press "<save>"
    Then the url should match "/user/preferences[.]php"
    And I should see "<saved>"
    When I follow "<player>"
    Then the url should match "/mod/smoothlingua/preferences[.]php[?]section=player$"
    And "//h1[normalize-space(.)='<player>']" "xpath_element" should exist
    And "form.mform[method='post'] input[name='sesskey']" "css_element" should exist
    And ".mform [name='userid']" "css_element" should not exist
    And "//form[contains(@class,'mform') and count(.//input[@type='checkbox'])=4 and count(.//select)=1 and not(.//select/@multiple)]" "xpath_element" should exist
    And "//label[normalize-space(.)='<hide>' and @for=//input[@type='checkbox' and @name='hidecompleted']/@id]" "xpath_element" should exist
    And "//label[normalize-space(.)='<expand>' and @for=//input[@type='checkbox' and @name='autoexpand']/@id]" "xpath_element" should exist
    And "//label[normalize-space(.)='<media>' and @for=//input[@type='checkbox' and @name='expandmedia']/@id]" "xpath_element" should exist
    And "//label[normalize-space(.)='<subtitles>' and @for=//input[@type='checkbox' and @name='subtitles']/@id]" "xpath_element" should exist
    And "//label[normalize-space(.)='<mode>' and @for=//select[@name='navigationmode']/@id]" "xpath_element" should exist
    And "//select[@name='navigationmode' and count(option)=2 and option[@value='contents' and normalize-space(.)='<contents>'] and option[@value='panel' and normalize-space(.)='<panel>']]" "xpath_element" should exist
    And ".mform a[href*='/user/editor.php'], .mform [name='preference_htmleditor']" "css_element" should not exist
    And the following fields match these values:
      | <hide>      | 0 |
      | <expand>    | 0 |
      | <media>     | 0 |
      | <subtitles> | 0 |
      | <mode>      | <contents> |
    And I set the following fields to these values:
      | <hide>      | 1 |
      | <expand>    | 0 |
      | <media>     | 1 |
      | <subtitles> | 0 |
      | <mode>      | <panel> |
    And I press "<save>"
    Then the url should match "/user/preferences[.]php"
    And I should see "<saved>"
    When I follow "<player>"
    And I set the following fields to these values:
      | <hide>      | 0 |
      | <expand>    | 1 |
      | <media>     | 0 |
      | <subtitles> | 1 |
      | <mode>      | <contents> |
    And I press "<cancel>"
    Then the url should match "/user/preferences[.]php"
    When I follow "<meeting>"
    And I set the following fields to these values:
      | <hour>     | 20 |
      | <minute>   | 19 |
      | <duration> | 66 |
    And I press "<cancel>"
    Then the url should match "/user/preferences[.]php"
    When I log out
    And I log in as "wren"
    And I follow "<preferences>" in the user menu
    And I follow "<meeting>"
    And the following fields match these values:
      | <hour>     |  |
      | <minute>   |  |
      | <duration> |  |
    And I set the following fields to these values:
      | <hour>     | 19 |
      | <minute>   | 30 |
      | <duration> | 25 |
    And I press "<save>"
    And I follow "<player>"
    And the following fields match these values:
      | <hide>      | 0 |
      | <expand>    | 0 |
      | <media>     | 0 |
      | <subtitles> | 0 |
      | <mode>      | <contents> |
    And I set the following fields to these values:
      | <hide>      | 0 |
      | <expand>    | 1 |
      | <media>     | 0 |
      | <subtitles> | 1 |
      | <mode>      | <contents> |
    And I press "<save>"
    And I log out
    And I log in as "robin"
    And I follow "<preferences>" in the user menu
    And I follow "<meeting>"
    And the following fields match these values:
      | <hour>     | 08 |
      | <minute>   | 05 |
      | <duration> | 45 |
    And I follow "<preferences>" in the user menu
    And I follow "<player>"
    And the following fields match these values:
      | <hide>      | 1 |
      | <expand>    | 0 |
      | <media>     | 1 |
      | <subtitles> | 0 |
      | <mode>      | <panel> |
    And I log out
    And I log in as "wren"
    And I follow "<preferences>" in the user menu
    And I follow "<meeting>"
    And the following fields match these values:
      | <hour>     | 19 |
      | <minute>   | 30 |
      | <duration> | 25 |
    And I follow "<preferences>" in the user menu
    And I follow "<player>"
    And the following fields match these values:
      | <hide>      | 0 |
      | <expand>    | 1 |
      | <media>     | 0 |
      | <subtitles> | 1 |
      | <mode>      | <contents> |

    Examples:
      | language | preferences | account | meeting | player | editor | hour | minute | duration | save | saved | cancel | hide | expand | media | subtitles | mode | contents | panel |
      | en | Preferences | User account | Default meeting settings | Lesson player settings | Editor preferences | Start hour | Start minute | Meeting duration (minutes) | Save changes | Changes saved | Cancel | Hide all completed cards | Expand all cards | Expand all media | Enable subtitles by default | Lesson navigation mode | Contents | Navigation panel |
      | ru | Настройки | Учетная запись пользователя | Настройки встреч по умолчанию | Настройки плеера уроков | Настройки редактора | Часы начала | Минуты начала | Длительность встречи (мин) | Сохранить | Изменения сохранены | Отмена | Скрывать все пройденные карточки | Разворачивать все карточки | Разворачивать все медиа | Включать субтитры по умолчанию | Режим навигации по уроку | Содержание | Навигационный блок |

  @sl_p02
  Scenario Outline: P02 Meeting start time and duration can be cleared independently and invalid changes are atomic
    Given the following "users" exist:
      | username | firstname | lastname | email             | lang       |
      | robin    | Robin     | Reed     | robin@example.com | <language> |
      | wren     | Wren      | Wood     | wren@example.com  | <language> |
    And I log in as "robin"
    When I follow "<preferences>" in the user menu
    And I follow "<meeting>"
    Then "html[lang='<language>']" "css_element" should exist
    And I set the following fields to these values:
      | <hour>     | 00 |
      | <minute>   | 00 |
      | <duration> | 1 |
    And I press "<save>"
    Then I should see "<saved>"
    When I follow "<meeting>"
    And the following fields match these values:
      | <hour>     | 00 |
      | <minute>   | 00 |
      | <duration> | 1 |
    And I set the following fields to these values:
      | <hour>     |  |
      | <minute>   |  |
      | <duration> | 1 |
    And I press "<save>"
    And I follow "<meeting>"
    And the following fields match these values:
      | <hour>     |  |
      | <minute>   |  |
      | <duration> | 1 |
    And I set the following fields to these values:
      | <hour>     |  |
      | <minute>   |  |
      | <duration> |  |
    And I press "<save>"
    And I follow "<meeting>"
    And the following fields match these values:
      | <hour>     |  |
      | <minute>   |  |
      | <duration> |  |
    And I set the following fields to these values:
      | <hour>     | 23 |
      | <minute>   | 59 |
      | <duration> |  |
    And I press "<save>"
    And I follow "<meeting>"
    And the following fields match these values:
      | <hour>     | 23 |
      | <minute>   | 59 |
      | <duration> |  |
    And I set the following fields to these values:
      | <hour>     | 12 |
      | <minute>   |  |
      | <duration> | 15 |
    And I press "<save>"
    Then I should see "<time-error>" in the "#id_error_minute" "css_element"
    When I follow "<preferences>" in the user menu
    And I follow "<meeting>"
    And the following fields match these values:
      | <hour>     | 23 |
      | <minute>   | 59 |
      | <duration> |  |
    And I set the following fields to these values:
      | <hour>     |  |
      | <minute>   | 15 |
      | <duration> | 15 |
    And I press "<save>"
    Then I should see "<time-error>" in the "#id_error_hour" "css_element"
    When I follow "<preferences>" in the user menu
    And I follow "<meeting>"
    And the following fields match these values:
      | <hour>     | 23 |
      | <minute>   | 59 |
      | <duration> |  |
    And I set the following fields to these values:
      | <hour>     | 24 |
      | <minute>   | 00 |
      | <duration> | 15 |
    And I press "<save>"
    Then I should see "<hour-error>" in the "#id_error_hour" "css_element"
    When I follow "<preferences>" in the user menu
    And I follow "<meeting>"
    And the following fields match these values:
      | <hour>     | 23 |
      | <minute>   | 59 |
      | <duration> |  |
    And I set the following fields to these values:
      | <hour>     | 12 |
      | <minute>   | 60 |
      | <duration> | 15 |
    And I press "<save>"
    Then I should see "<minute-error>" in the "#id_error_minute" "css_element"
    When I follow "<preferences>" in the user menu
    And I follow "<meeting>"
    And the following fields match these values:
      | <hour>     | 23 |
      | <minute>   | 59 |
      | <duration> |  |
    And I set the following fields to these values:
      | <hour>     | 21 |
      | <minute>   | 45 |
      | <duration> | 0 |
    And I press "<save>"
    Then I should see "<duration-error>" in the "#id_error_durationmins" "css_element"
    When I follow "<preferences>" in the user menu
    And I follow "<meeting>"
    And the following fields match these values:
      | <hour>     | 23 |
      | <minute>   | 59 |
      | <duration> |  |
    And I set the following fields to these values:
      | <hour>     | 21 |
      | <minute>   | 45 |
      | <duration> | 1.5 |
    And I press "<save>"
    Then I should see "<duration-error>" in the "#id_error_durationmins" "css_element"
    When I follow "<preferences>" in the user menu
    And I follow "<meeting>"
    And the following fields match these values:
      | <hour>     | 23 |
      | <minute>   | 59 |
      | <duration> |  |

    Examples:
      | language | preferences | meeting | hour | minute | duration | save | saved | time-error | hour-error | minute-error | duration-error |
      | en | Preferences | Default meeting settings | Start hour | Start minute | Meeting duration (minutes) | Save changes | Changes saved | Enter both the start hour and minute, or leave both blank. | Enter a whole number from 0 to 23. | Enter a whole number from 0 to 59. | Enter a positive duration in whole minutes within the supported calendar range. |
      | ru | Настройки | Настройки встреч по умолчанию | Часы начала | Минуты начала | Длительность встречи (мин) | Сохранить | Изменения сохранены | Укажите часы и минуты начала либо оставьте оба поля пустыми. | Введите целое число от 0 до 23. | Введите целое число от 0 до 59. | Введите положительную длительность в целых минутах в пределах допустимого календарного диапазона. |

  @sl_p03
  Scenario: P03 Only an authorised owner's valid form submission changes the seven profile preferences
    Given the following "users" exist:
      | username | firstname | lastname | email              |
      | robin    | Robin     | Reed     | robin@example.com  |
      | wren     | Wren      | Wood     | wren@example.com   |
      | outsider | Gray      | Finch    | gray@example.com   |
    And the following "roles" exist:
      | name                  | shortname    |
      | No own profile edits  | noprofile    |
    And the following "permission overrides" exist:
      | capability                  | permission | role      | contextlevel | reference |
      | moodle/user:editownprofile  | Prohibit   | noprofile | System       |           |
    And the following "role assigns" exist:
      | user     | role      | contextlevel | reference |
      | outsider | noprofile | System       |           |
    When I visit "/mod/smoothlingua/preferences.php?section=meeting"
    Then the url should match "/login/index[.]php"
    And ".mform input[name='durationmins']" "css_element" should not exist
    When I log out
    And I log in as "guest"
    Then I should see "You are currently using guest access"
    When I open the SmoothLingua "player" preference section and receive "Cannot edit this user's preferences"
    When I log out
    And I log in as "outsider"
    And I visit "/user/preferences.php"
    Then "a[href*='/mod/smoothlingua/preferences.php']" "css_element" should not exist
    When I open the SmoothLingua "meeting" preference section and receive "Cannot edit this user's preferences"
    When I log out
    And I log in as "admin"
    And I am on the "robin" "user > profile" page
    And I click on "Preferences" "link" in the ".profile_tree" "css_element"
    Then the url should match "/user/preferences[.]php[?].*userid=[0-9]+"
    And "a[href*='/user/editadvanced.php']" "css_element" should exist
    And "a[href*='/mod/smoothlingua/preferences.php']" "css_element" should not exist
    When I log out
    And I log in as "robin"
    And I follow "Preferences" in the user menu
    And I follow "Default meeting settings"
    And I set the following fields to these values:
      | Start hour                 | 08 |
      | Start minute               | 05 |
      | Meeting duration (minutes) | 45 |
    And I press "Save changes"
    And I send the SmoothLingua "player" preference form with "rendered defaults"
    Then the url should match "/user/preferences[.]php"
    And I should see "Changes saved"
    And I record "7" SmoothLingua profile preferences for "robin"
    And I record "0" SmoothLingua profile preferences for "wren"
    When I open the SmoothLingua "unknown" preference section and receive "Invalid parameter value detected"
    Then the recorded SmoothLingua profile preferences for "robin" should be unchanged
    When I send the SmoothLingua "meeting" preference form with "fields in GET"
    Then the following fields match these values:
      | Start hour                 | 08 |
      | Start minute               | 05 |
      | Meeting duration (minutes) | 45 |
    And the recorded SmoothLingua profile preferences for "robin" should be unchanged
    When I send the SmoothLingua "player" preference form with "fields in GET"
    Then the field "Lesson navigation mode" matches value "Contents"
    And the recorded SmoothLingua profile preferences for "robin" should be unchanged
    When I send the SmoothLingua "player" preference form with "foreign owner" and receive "Invalid parameter value detected"
    Then the recorded SmoothLingua profile preferences for "robin" should be unchanged
    And the recorded SmoothLingua profile preferences for "wren" should be unchanged
    When I send the SmoothLingua "player" preference form with "different section" and receive "Invalid parameter value detected"
    Then the recorded SmoothLingua profile preferences for "robin" should be unchanged
    When I send the SmoothLingua "player" preference form with "other form marker"
    Then ".mform select[name='navigationmode']" "css_element" should exist
    And the field "Lesson navigation mode" matches value "Contents"
    And the recorded SmoothLingua profile preferences for "robin" should be unchanged
    When I send the SmoothLingua "player" preference form with "no session key" and receive "Your session has most likely timed out. Please check if you are logged in or go back to the previous screen and reload the page."
    Then the recorded SmoothLingua profile preferences for "robin" should be unchanged
    When I send the SmoothLingua "player" preference form with "no navigation mode"
    Then I should see "Select Contents or Navigation panel." in the "#id_error_navigationmode" "css_element"
    And the recorded SmoothLingua profile preferences for "robin" should be unchanged
    When I send the SmoothLingua "player" preference form with "unknown navigation mode"
    Then I should see "Select Contents or Navigation panel." in the "#id_error_navigationmode" "css_element"
    And the recorded SmoothLingua profile preferences for "robin" should be unchanged
    When I send the SmoothLingua "player" preference form with "array navigation mode"
    Then I should see "Select Contents or Navigation panel." in the "#id_error_navigationmode" "css_element"
    And the recorded SmoothLingua profile preferences for "robin" should be unchanged
    And the recorded SmoothLingua profile preferences for "wren" should be unchanged
    When I log out
    And I log in as "robin"
    And I follow "Preferences" in the user menu
    And I follow "Default meeting settings"
    Then the following fields match these values:
      | Start hour                 | 08 |
      | Start minute               | 05 |
      | Meeting duration (minutes) | 45 |
    When I follow "Preferences" in the user menu
    And I follow "Lesson player settings"
    Then the following fields match these values:
      | Hide all completed cards   | 0        |
      | Expand all cards            | 0        |
      | Expand all media            | 0        |
      | Enable subtitles by default | 0        |
      | Lesson navigation mode      | Contents |

  @javascript @sl_p04
  Scenario Outline: P04 Navigation mode follows the profile and an explicit local false stays in its lesson
    Given the following "users" exist:
      | username | firstname | lastname | email             | lang       |
      | robin    | Robin     | Reed     | robin@example.com | <language> |
      | wren     | Wren      | Wood     | wren@example.com  | <language> |
      | coach    | Taylor    | Finch    | coach@example.com | en         |
      | jay      | Jay       | Finch    | jay@example.com   | en         |
    And the following "courses" exist:
      | fullname     | shortname | format |
      | Course Cedar | CEDAR     | topics |
      | Course Hazel | HAZEL     | topics |
    And the following "course enrolments" exist:
      | user  | course | role           |
      | robin | CEDAR  | student        |
      | wren  | CEDAR  | student        |
      | jay   | CEDAR  | student        |
      | coach | CEDAR  | editingteacher |
      | robin | HAZEL  | student        |
      | wren  | HAZEL  | student        |
    And the following "groups" exist:
      | name   | course | idnumber |
      | Pair A | CEDAR  | cedar-a  |
      | Pair B | CEDAR  | cedar-b  |
    And the following "group members" exist:
      | group   | user  |
      | cedar-a | robin |
      | cedar-a | wren  |
      | cedar-b | robin |
      | cedar-b | jay   |
    And the following SmoothLingua lesson "Cedar fieldwork" is published in "CEDAR":
      | id        | parent    | type     | title               | answer | page   |
      | primer    |           | text     | Cedar introduction  |        | primer |
      | routes    |           | variants | Cedar routes        |        | field  |
      | shared    | routes    | text     | Common field notice |        | field  |
      | sharedjob | routes    | task     | Common field work   |        | field  |
      | sharedq   | sharedjob | question | Common field colour | red    | field  |
      | north     | routes    | variant  | North               |        | field  |
      | northdoc  | north     | file     | North cedar handout |        | field  |
      | northjob  | north     | task     | North field work    |        | field  |
      | northq    | northjob  | question | North field colour  | red    | field  |
      | south     | routes    | variant  | South               |        | field  |
      | southdoc  | south     | file     | South cedar handout |        | field  |
      | southjob  | south     | task     | South field work    |        | field  |
      | southq    | southjob  | question | South field colour  | red    | field  |
    And the SmoothLingua lesson "Cedar fieldwork" has group mode "Visible groups"
    And the SmoothLingua navigation lesson with title "Lesson Pine" is published as "Activity Maple" in course "HAZEL"
    And I log in as "coach"
    And I open the SmoothLingua "speech" assignments page for "CEDAR"
    And I set the field "Select Cedar routes" to "1"
    And I preview SmoothLingua "Replace groups" in "Pair" mode for "Pair A,Pair B"
    And I press "Apply changes"
    And I log out
    And I log in as "wren"
    And I follow "<preferences>" in the user menu
    And I follow "<player>"
    And I set the field "<expand>" to "1"
    And I press "<save>"
    And I log out
    And I log in as "robin"
    And I follow "<preferences>" in the user menu
    And I follow "<player>"
    And I set the following fields to these values:
      | <hide>      | 0          |
      | <expand>    | 1          |
      | <media>     | 1          |
      | <subtitles> | 0          |
      | <mode>      | <contents> |
    And I press "<save>"
    When I am on the "Cedar fieldwork" "smoothlingua activity" page
    Then "//h3[normalize-space(.)='Primer']" "xpath_element" should be visible
    And I open the SmoothLingua settings drawer
    And the SmoothLingua drawer should list "contents" blocks in "<language>"
    And the field "<expand>" in the "[data-sl-settings]" "css_element" matches value "1"
    And I set the field "<expand>" in the "[data-sl-settings]" "css_element" to "0"
    And I wait until the page is ready
    And the field "<expand>" in the "[data-sl-settings]" "css_element" matches value "0"
    When I select SmoothLingua page "Field" in the "contents" navigation
    And I open the SmoothLingua settings drawer
    Then I should see "Field" in the "[data-sl-nav] a[aria-current='page']" "css_element"
    When I choose the SmoothLingua composition "Pair B"
    Then "//h3[normalize-space(.)='Field']" "xpath_element" should be visible
    And I should see "Pair B" in the "[data-sl-assignment-link][aria-current='true']" "css_element"
    And I remember the selected SmoothLingua branch address
    And I open the SmoothLingua settings drawer
    And the field "<expand>" in the "[data-sl-settings]" "css_element" matches value "0"
    And the field "<media>" in the "[data-sl-settings]" "css_element" matches value "1"
    And "[name='navigationmode'], [name='preference_htmleditor']" "css_element" should not exist
    And I should not see "<mode>" in the "[data-sl-settings]" "css_element"
    When I follow "<preferences>" in the user menu
    And I follow "<player>"
    Then the following fields match these values:
      | <hide>      | 0          |
      | <expand>    | 1          |
      | <media>     | 1          |
      | <subtitles> | 0          |
      | <mode>      | <contents> |
    When I set the field "<mode>" to "<panel>"
    And I press "<save>"
    And I follow "<player>"
    Then the following fields match these values:
      | <hide>      | 0       |
      | <expand>    | 1       |
      | <media>     | 1       |
      | <subtitles> | 0       |
      | <mode>      | <panel> |
    When I open the remembered SmoothLingua branch address
    Then "//h3[normalize-space(.)='Field']" "xpath_element" should be visible
    And I should see "Pair B" in the "[data-sl-assignment-link][aria-current='true']" "css_element"
    And I open the SmoothLingua settings drawer
    And the SmoothLingua drawer should list "panel" blocks in "<language>"
    And the field "<pages>" matches value "Field"
    And the field "<expand>" in the "[data-sl-settings]" "css_element" matches value "0"
    And the field "<media>" in the "[data-sl-settings]" "css_element" matches value "1"
    And "[name='navigationmode'], [name='preference_htmleditor']" "css_element" should not exist
    And I should not see "<mode>" in the "[data-sl-settings]" "css_element"
    When I select SmoothLingua page "Primer" in the "panel" navigation
    Then "//h3[normalize-space(.)='Primer']" "xpath_element" should be visible
    When I am on the "HAZEL" "course" page
    And I click on "Activity Maple" "link" in the "region-main" "region"
    Then the SmoothLingua primary heading should be "Lesson Pine"
    And I open the SmoothLingua settings drawer
    Then the SmoothLingua drawer should list "panel" blocks in "<language>"
    And the field "<expand>" in the "[data-sl-settings]" "css_element" matches value "1"
    When I log out
    And I log in as "robin"
    And I open the remembered SmoothLingua branch address with navigationmode "contents"
    And I open the SmoothLingua settings drawer
    Then the SmoothLingua drawer should list "panel" blocks in "<language>"
    And I should see "Pair B" in the "[data-sl-assignment-link][aria-current='true']" "css_element"
    And the field "<expand>" in the "[data-sl-settings]" "css_element" matches value "0"
    When I log out
    And I am on the "Cedar fieldwork" "smoothlingua activity" page logged in as "wren"
    And I open the SmoothLingua settings drawer
    Then the SmoothLingua drawer should list "contents" blocks in "<language>"
    And the field "<expand>" in the "[data-sl-settings]" "css_element" matches value "1"
    And the field "<media>" in the "[data-sl-settings]" "css_element" matches value "0"
    When I log out
    And I log in as "robin"
    And I follow "<preferences>" in the user menu
    And I follow "<player>"
    And I set the following fields to these values:
      | <expand> | 0          |
      | <media>  | 0          |
      | <mode>   | <contents> |
    And I press "<save>"
    And I am on the "HAZEL" "course" page
    And I click on "Activity Maple" "link" in the "region-main" "region"
    Then the SmoothLingua primary heading should be "Lesson Pine"
    And I open the SmoothLingua settings drawer
    Then the SmoothLingua drawer should list "contents" blocks in "<language>"
    And the field "<expand>" in the "[data-sl-settings]" "css_element" matches value "0"
    And the field "<media>" in the "[data-sl-settings]" "css_element" matches value "0"
    When I follow "<preferences>" in the user menu
    And I follow "<player>"
    And I set the field "<expand>" to "1"
    And I press "<save>"
    And I am on the "HAZEL" "course" page
    And I click on "Activity Maple" "link" in the "region-main" "region"
    Then the SmoothLingua primary heading should be "Lesson Pine"
    And I open the SmoothLingua settings drawer
    Then the field "<expand>" in the "[data-sl-settings]" "css_element" matches value "1"
    When I open the remembered SmoothLingua branch address
    And I open the SmoothLingua settings drawer
    Then the SmoothLingua drawer should list "contents" blocks in "<language>"
    And "//h3[normalize-space(.)='Field']" "xpath_element" should be visible
    And I should see "Pair B" in the "[data-sl-assignment-link][aria-current='true']" "css_element"
    And the field "<expand>" in the "[data-sl-settings]" "css_element" matches value "0"
    And the field "<media>" in the "[data-sl-settings]" "css_element" matches value "0"

    Examples:
      | language | preferences | player                    | save         | hide                               | expand                 | media                  | subtitles                    | mode                    | contents   | panel               | pages         |
      | en       | Preferences | Lesson player settings    | Save changes | Hide all completed cards           | Expand all cards       | Expand all media       | Enable subtitles by default  | Lesson navigation mode  | Contents   | Navigation panel    | Lesson pages  |
      | ru       | Настройки   | Настройки плеера уроков   | Сохранить    | Скрывать все пройденные карточки    | Разворачивать все карточки | Разворачивать все медиа | Включать субтитры по умолчанию | Режим навигации по уроку | Содержание | Навигационный блок  | Страницы урока |
