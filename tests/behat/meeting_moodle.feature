@mod @mod_smoothlingua @mod_smoothlingua_meeting
Feature: SmoothLingua meetings use Moodle notifications, accessible forms and personal calendars

  Background:
    Given the following config values are set as admin:
      | forcetimezone | 99 |
    And the following "courses" exist:
      | shortname | fullname            | format |
      | K         | Scheduling course K | topics |
    And the following "users" exist:
      | username | firstname | lastname | idnumber  | lang | timezone |
      | teacher  | Ellis     | Moss     | teacher-e | en   | UTC      |
    And the following "course enrolments" exist:
      | user    | course | role           |
      | teacher | K      | editingteacher |
    And the following "groups" exist:
      | idnumber | name       | course |
      | P        | Cedar pair | K      |
    And the following SmoothLingua lesson "Fieldwork" is published in "K":
      | id | parent | type     | title      | page |
      | s1 |        | speaking | Field task | field |
    And the SmoothLingua lesson "Fieldwork" has group mode "Visible groups"

  @javascript
  Scenario: D01 The original notification goes only to the invitee and its GET link never casts a vote
    Given the following config values are set as admin:
      | message_provider_mod_smoothlingua_meetingnotification_enabled | popup | message |
    And the following "users" exist:
      | username | firstname | lastname | idnumber  | lang | timezone |
      | anna     | Anna      | Moss     | learner-a | en   | UTC      |
      | boris    | Boris     | Moss     | learner-b | en   | UTC      |
      | outsider | Nina      | Moss     | learner-o | en   | UTC      |
    And the following "course enrolments" exist:
      | user     | course | role    |
      | anna     | K      | student |
      | boris    | K      | student |
      | outsider | K      | student |
    And the following "group members" exist:
      | user  | group |
      | anna  | P     |
      | boris | P     |
    And I log in as "teacher"
    And I open the SmoothLingua "speech" assignments page for "K"
    And I set the field "Select Field task" to "1"
    And I preview SmoothLingua "Replace groups" in "Pair" mode for "Cedar pair"
    And I press "Apply changes"
    And I log out
    And I am on the "Fieldwork" "smoothlingua activity" page logged in as "anna"
    And I open the meeting planner from player card "s1"
    And I fill the meeting interval 7 days from today at "12:00" for 45 minutes
    And I press "Propose a time"
    And I remember the meeting address as "invited meeting"
    When I run the scheduled task "\mod_smoothlingua\task\dispatch_meeting_notices"
    And I run all adhoc tasks
    And I run the scheduled task "\mod_smoothlingua\task\dispatch_meeting_notices"
    And I run all adhoc tasks
    Then Moodle should show 0 notifications with subject "Meeting time proposed"
    When I log out
    And I log in as "outsider"
    Then Moodle should show 0 notifications with subject "Meeting time proposed"
    When I log out
    And I log in as "boris"
    Then Moodle should show 1 notifications with subject "Meeting time proposed"
    And I remember the plain text acceptance link in "Meeting time proposed" for "boris"
    When I log out
    And I log in as "anna"
    Then the saved meeting notification link should deny access to the current user
    When I visit the remembered meeting address "invited meeting"
    Then current time votes should be accepted by "Anna Moss" and pending for "Boris Moss"
    When I log out
    And I log in as "boris"
    And I open the saved meeting notification link
    Then "Accept time" "button" should exist
    And current time votes should be accepted by "Anna Moss" and pending for "Boris Moss"
    When I press "Cancel"
    Then the meeting address should match "invited meeting"
    And current time votes should be accepted by "Anna Moss" and pending for "Boris Moss"
    When I open the saved meeting notification link
    And I press "Accept time"
    Then I should see "Confirmed" in the "[data-meeting-current]" "css_element"
    And current time votes should be accepted by "Anna Moss|Boris Moss" and pending for ""
    When I run the scheduled task "\mod_smoothlingua\task\dispatch_meeting_notices"
    And I run all adhoc tasks
    And I run the scheduled task "\mod_smoothlingua\task\dispatch_meeting_notices"
    And I run all adhoc tasks
    Then Moodle should show 1 notifications with subject "Meeting time confirmed"
    When I open the saved meeting notification link
    Then I should see "Confirmed" in the "[data-meeting-current]" "css_element"
    And I should see "The meeting changed. Review its current status before taking action."
    And "Accept time" "button" should not exist
    When I log out
    And I log in as "anna"
    Then Moodle should show 1 notifications with subject "Meeting time confirmed"

  @sl_meeting_defaults
  Scenario: M03 A Berlin spring clock change rejects the nonexistent hour
    Given the following "users" exist:
      | username | firstname | lastname | idnumber  | lang | timezone      |
      | anna     | Anna      | Moss     | learner-a | en   | Europe/Berlin |
      | boris    | Boris     | Moss     | learner-b | en   | UTC           |
    And the following "course enrolments" exist:
      | user  | course | role    |
      | anna  | K      | student |
      | boris | K      | student |
    And the following "group members" exist:
      | user  | group |
      | anna  | P     |
      | boris | P     |
    And I log in as "teacher"
    And I open the SmoothLingua "speech" assignments page for "K"
    And I set the field "Select Field task" to "1"
    And I preview SmoothLingua "Replace groups" in "Pair" mode for "Cedar pair"
    And I press "Apply changes"
    And I log out
    And I am on the "Fieldwork" "smoothlingua activity" page logged in as "anna"
    And I open meeting settings from "Preferences" using "Default meeting settings"
    And I set the field "Start hour" to "02"
    And I set the field "Start minute" to "30"
    And I set the field "Meeting duration (minutes)" to "45"
    And I press "Save changes"
    And I am on the "Fieldwork" "smoothlingua activity" page
    And I time the opening of a meeting form
    And I open the meeting planner from player card "s1"
    Then the new meeting form should use "Europe/Berlin" with start "02:30" and duration 45
    When I choose the date of the future Berlin "March" transition
    And I press "Propose a time"
    Then I should see "This local time does not exist in your time zone."
    And the meeting form should retain the future Berlin "March" transition
    When I open My meetings in course "K"
    Then I should see "No meetings are available in this section."

  @sl_meeting_defaults
  Scenario Outline: M03 A Berlin autumn clock change requires a UTC offset and keeps elapsed duration
    Given the following "users" exist:
      | username | firstname | lastname | idnumber  | lang | timezone      |
      | anna     | Anna      | Moss     | learner-a | en   | Europe/Berlin |
      | boris    | Boris     | Moss     | learner-b | en   | UTC           |
    And the following "course enrolments" exist:
      | user  | course | role    |
      | anna  | K      | student |
      | boris | K      | student |
    And the following "group members" exist:
      | user  | group |
      | anna  | P     |
      | boris | P     |
    And I log in as "teacher"
    And I open the SmoothLingua "speech" assignments page for "K"
    And I set the field "Select Field task" to "1"
    And I preview SmoothLingua "Replace groups" in "Pair" mode for "Cedar pair"
    And I press "Apply changes"
    And I log out
    And I am on the "Fieldwork" "smoothlingua activity" page logged in as "anna"
    And I open meeting settings from "Preferences" using "Default meeting settings"
    And I set the field "Start hour" to "02"
    And I set the field "Start minute" to "30"
    And I set the field "Meeting duration (minutes)" to "45"
    And I press "Save changes"
    And I am on the "Fieldwork" "smoothlingua activity" page
    And I time the opening of a meeting form
    And I open the meeting planner from player card "s1"
    Then the new meeting form should use "Europe/Berlin" with start "02:30" and duration 45
    When I choose the date of the future Berlin "October" transition
    And I press "Propose a time"
    Then I should see "This local time occurs twice. Choose the UTC offset."
    And the meeting offset choices should be "UTC+02:00" and "UTC+01:00"
    And the meeting form should retain the future Berlin "October" transition
    When I set the field "UTC offset for this local time" to "<offset>"
    And I press "Propose a time"
    And I remember the meeting address as "Berlin meeting"
    When I log out
    And I log in as "boris"
    And I visit the remembered meeting address "Berlin meeting"
    Then the current meeting should show the autumn transition at "<start>" UTC for 45 minutes
    When I follow "Accept time"
    And I press "Accept time"
    Then I should see "Confirmed" in the "[data-meeting-current]" "css_element"
    And the current meeting should show the autumn transition at "<start>" UTC for 45 minutes
    When I open the Moodle calendar for the Berlin autumn transition
    Then the calendar day should show 1 SmoothLingua meeting events
    And the Moodle calendar should show the autumn transition at "<start>" UTC for 45 minutes

    Examples:
      | offset    | start |
      | UTC+02:00 | 00:30 |
      | UTC+01:00 | 01:30 |

  @javascript
  Scenario: D03 A participant can reach the meeting form, correct it and open the lesson by keyboard
    Given the following "users" exist:
      | username | firstname | lastname | idnumber  | lang | timezone |
      | anna     | Anna      | Moss     | learner-a | en   | UTC      |
      | boris    | Boris     | Moss     | learner-b | en   | UTC      |
    And the following "course enrolments" exist:
      | user  | course | role    |
      | anna  | K      | student |
      | boris | K      | student |
    And the following "group members" exist:
      | user  | group |
      | anna  | P     |
      | boris | P     |
    And I log in as "teacher"
    And I open the SmoothLingua "speech" assignments page for "K"
    And I set the field "Select Field task" to "1"
    And I preview SmoothLingua "Replace groups" in "Pair" mode for "Cedar pair"
    And I press "Apply changes"
    And I log out
    And I am on the "Fieldwork" "smoothlingua activity" page logged in as "anna"
    And I set the focus on the "[data-sl-node-source='s1'] [id^='action-menu-toggle-']" "css_element"
    Then the focused meeting control should be named "Actions"
    When I press the space key
    Then the focused meeting control should be named "Export lesson answers"
    When I press the end key
    Then the focused meeting control should be named "Plan meeting"
    When I press the enter key
    Then I should see "Time zone"
    And I should see "UTC"
    When I fill the meeting interval 7 days from today at "12:20" for 45 minutes
    And I set the focus on the "Local year" "field"
    Then the focused meeting control should be named "Local year"
    When I press the tab key
    Then the focused meeting control should be named "Local month"
    When I press the tab key
    Then the focused meeting control should be named "Local day"
    When I press the tab key
    Then the focused meeting control should be named "Local hour (24-hour clock)"
    When I press the tab key
    Then the focused meeting control should be named "Local minute"
    When I press the ctrl a key
    And I press the 0 key
    And I press the tab key
    Then the focused meeting control should be named "Duration in minutes"
    When I press the ctrl a key
    And I press the 0 key
    And I press the tab key
    Then the focused meeting control should be named "Propose a time"
    When I press the enter key
    Then I should see "Enter a positive duration in whole minutes."
    And the meeting field "durationmins" should describe the error "Enter a positive duration in whole minutes."
    When I set the focus on the "Duration in minutes" "field"
    And I press the shift tab key
    Then the focused meeting control should be named "Local minute"
    When I press the tab key
    And I press the ctrl a key
    And I press the 4 key
    And I press the 5 key
    And I press the tab key
    Then the focused meeting control should be named "Propose a time"
    When I press the space key
    Then the meeting result "Meeting updated." should receive focus and be announced
    And I should see "Awaiting confirmation" in the "[data-meeting-current]" "css_element"
    And I remember the meeting address as "keyboard meeting"
    When I log out
    And I log in as "boris"
    And I visit the remembered meeting address "keyboard meeting"
    And I set the focus on the "Accept time" "link"
    Then the focused meeting control should be named "Accept time"
    When I press the enter key
    Then the focused element is "#smoothlingua-meeting-action" "css_element"
    When I press the tab key
    Then the focused meeting control should be named "Accept time"
    When I press the space key
    Then the meeting result "Meeting updated." should receive focus and be announced
    And I should see "Confirmed" in the "[data-meeting-current]" "css_element"
    When I press the tab key
    Then the focused meeting control should be named "Fieldwork"
    When I press the enter key
    Then the Moodle calendar lesson address should open lesson "Fieldwork" in "K"

  @javascript
  Scenario: D04 Moodle displays the chat, meeting and personal event in English for English profiles
    Given the following "users" exist:
      | username | firstname | lastname | idnumber  | lang | timezone |
      | anna     | Anna      | Moss     | learner-a | en   | UTC      |
      | boris    | Boris     | Moss     | learner-b | en   | UTC      |
      | outsider | Nina      | Moss     | learner-o | en   | UTC      |
    And the following "course enrolments" exist:
      | user     | course | role    |
      | anna     | K      | student |
      | boris    | K      | student |
      | outsider | K      | student |
    And the following "group members" exist:
      | user  | group |
      | anna  | P     |
      | boris | P     |
    And I log in as "teacher"
    And I open the SmoothLingua "speech" assignments page for "K"
    And I set the field "Select Field task" to "1"
    And I preview SmoothLingua "Replace groups" in "Pair" mode for "Cedar pair"
    And I press "Apply changes"
    And I log out
    When I am on the "Fieldwork" "smoothlingua activity" page logged in as "anna"
    Then the player speaking link for "s1" should be named exactly "Show in chat: Boris Moss"
    When I open the player speaking chat for "s1"
    Then I should see "There are no messages in this chat yet." in the "[data-speaking-empty]" "css_element"
    And I should see "Plan meeting" in the "[data-speaking-chat]" "css_element"
    And the Moodle meeting region "[data-speaking-chat]" should omit untranslated strings and "Запланировать встречу"
    When I follow "Plan meeting"
    Then "Duration in minutes" "field" should exist
    And I should see "Time zone"
    And the Moodle meeting region "form.mform" should omit untranslated strings and "Длительность в минутах"
    When I fill the meeting interval 7 days from today at "12:00" for 0 minutes
    And I press "Propose a time"
    Then I should see "Enter a positive duration in whole minutes."
    And the meeting field "durationmins" should describe the error "Enter a positive duration in whole minutes."
    And the Moodle meeting region "form.mform" should omit untranslated strings and "Введите положительную длительность в целых минутах."
    When I set the field "Duration in minutes" to "45"
    And I press "Propose a time"
    And I remember the meeting address as "localized meeting"
    Then I should see "Awaiting confirmation" in the "[data-meeting-current]" "css_element"
    And the Moodle meeting region "[data-meeting-current]" should omit untranslated strings and "Ожидается подтверждение"
    When I log out
    And I log in as "boris"
    And I open My meetings in course "K"
    Then I should see "My meetings"
    And the Moodle meeting region "[role='main']" should omit untranslated strings and "Мои встречи"
    When I open meeting row "localized meeting"
    And I follow "Accept time"
    And I press "Accept time"
    Then I should see "Confirmed" in the "[data-meeting-current]" "css_element"
    And the Moodle meeting region "[data-meeting-current]" should omit untranslated strings and "Подтверждено"
    When I open the Moodle calendar day 7 days from today
    Then the calendar day should show 1 SmoothLingua meeting events
    And I should see "SmoothLingua meeting" in the "[data-event-component='mod_smoothlingua']" "css_element"
    And the Moodle calendar should show "Open lesson" opening lesson "Fieldwork" in "K"
    And the Moodle meeting region "[data-event-component='mod_smoothlingua']" should omit untranslated strings and "Открыть урок"
    When I log out
    And I log in as "anna"
    And I open the Moodle calendar day 7 days from today
    Then the calendar day should show 1 SmoothLingua meeting events
    And I should see "SmoothLingua meeting" in the "[data-event-component='mod_smoothlingua']" "css_element"
    And the Moodle calendar should show "Open lesson" opening lesson "Fieldwork" in "K"
    And the Moodle meeting region "[data-event-component='mod_smoothlingua']" should omit untranslated strings and "Открыть урок"
    When I log out
    And I log in as "outsider"
    Then the meeting address "localized meeting" should show denial "This meeting or planning action is unavailable." without revealing "Встреча или действие по планированию недоступны.|[[meetingunavailable]]"
    When I open the Moodle calendar day 7 days from today
    Then the calendar day should show 0 SmoothLingua meeting events

  @javascript @sl_meeting_ru
  Scenario: D05 Moodle displays the chat, meeting and personal event in Russian for Russian profiles
    Given the following "users" exist:
      | username | firstname | lastname | idnumber  | lang | timezone |
      | anna     | Anna      | Moss     | learner-a | ru   | UTC      |
      | boris    | Boris     | Moss     | learner-b | ru   | UTC      |
      | outsider | Nina      | Moss     | learner-o | ru   | UTC      |
    And the following "course enrolments" exist:
      | user     | course | role    |
      | anna     | K      | student |
      | boris    | K      | student |
      | outsider | K      | student |
    And the following "group members" exist:
      | user  | group |
      | anna  | P     |
      | boris | P     |
    And I log in as "teacher"
    And I open the SmoothLingua "speech" assignments page for "K"
    And I set the field "Select Field task" to "1"
    And I preview SmoothLingua "Replace groups" in "Pair" mode for "Cedar pair"
    And I press "Apply changes"
    And I log out
    When I am on the "Fieldwork" "smoothlingua activity" page logged in as "anna"
    Then the player speaking link for "s1" should be named exactly "Показать в чате: Boris Moss"
    When I open the player speaking chat for "s1"
    Then I should see "В этом чате пока нет сообщений." in the "[data-speaking-empty]" "css_element"
    And I should see "Запланировать встречу" in the "[data-speaking-chat]" "css_element"
    And the Moodle meeting region "[data-speaking-chat]" should omit untranslated strings and "Plan meeting"
    When I follow "Запланировать встречу"
    Then "Длительность в минутах" "field" should exist
    And I should see "Часовой пояс"
    And the Moodle meeting region "form.mform" should omit untranslated strings and "Duration in minutes"
    When I fill the meeting interval 7 days from today at "12:00" for 0 minutes
    And I press "Предложить время"
    Then I should see "Введите положительную длительность в целых минутах."
    And the meeting field "durationmins" should describe the error "Введите положительную длительность в целых минутах."
    And the Moodle meeting region "form.mform" should omit untranslated strings and "Enter a positive duration in whole minutes."
    When I set the field "Длительность в минутах" to "45"
    And I press "Предложить время"
    And I remember the meeting address as "localized meeting"
    Then I should see "Ожидается подтверждение" in the "[data-meeting-current]" "css_element"
    And the Moodle meeting region "[data-meeting-current]" should omit untranslated strings and "Awaiting confirmation"
    When I log out
    And I log in as "boris"
    And I open My meetings in course "K"
    Then I should see "Мои встречи"
    And the Moodle meeting region "[role='main']" should omit untranslated strings and "My meetings"
    When I open meeting row "localized meeting"
    And I follow "Принять время"
    And I press "Принять время"
    Then I should see "Подтверждено" in the "[data-meeting-current]" "css_element"
    And the Moodle meeting region "[data-meeting-current]" should omit untranslated strings and "Confirmed"
    When I open the Moodle calendar day 7 days from today
    Then the calendar day should show 1 SmoothLingua meeting events
    And I should see "Встреча SmoothLingua" in the "[data-event-component='mod_smoothlingua']" "css_element"
    And the Moodle calendar should show "Открыть урок" opening lesson "Fieldwork" in "K"
    And the Moodle meeting region "[data-event-component='mod_smoothlingua']" should omit untranslated strings and "Open lesson"
    When I log out
    And I log in as "anna"
    And I open the Moodle calendar day 7 days from today
    Then the calendar day should show 1 SmoothLingua meeting events
    And I should see "Встреча SmoothLingua" in the "[data-event-component='mod_smoothlingua']" "css_element"
    And the Moodle calendar should show "Открыть урок" opening lesson "Fieldwork" in "K"
    And the Moodle meeting region "[data-event-component='mod_smoothlingua']" should omit untranslated strings and "Open lesson"
    When I log out
    And I log in as "outsider"
    Then the meeting address "localized meeting" should show denial "Встреча или действие по планированию недоступны." without revealing "This meeting or planning action is unavailable.|[[meetingunavailable]]"
    When I open the Moodle calendar day 7 days from today
    Then the calendar day should show 0 SmoothLingua meeting events

  @javascript @sl_meeting_defaults
  Scenario Outline: M01 The standard profile controls apply independently to a new local interval
    Given the following "users" exist:
      | username | firstname | lastname | idnumber  | lang   | timezone |
      | anna     | Anna      | Moss     | learner-a | <lang> | <zone>   |
      | boris    | Boris     | Moss     | learner-b | en     | UTC      |
    And the following "course enrolments" exist:
      | user  | course | role    |
      | anna  | K      | student |
      | boris | K      | student |
    And the following "group members" exist:
      | user  | group |
      | anna  | P     |
      | boris | P     |
    And the following SmoothLingua lesson "Riverwork" is published in "K":
      | id | parent | type     | title      | page  |
      | s2 |        | speaking | River task | river |
    And the SmoothLingua lesson "Riverwork" has group mode "Visible groups"
    And I log in as "teacher"
    And I open the SmoothLingua "speech" assignments page for "K"
    And I set the field "Select Field task" to "1"
    And I set the field "Select River task" to "1"
    And I preview SmoothLingua "Replace groups" in "Pair" mode for "Cedar pair"
    And I press "Apply changes"
    And I log out
    And I am on the "Fieldwork" "smoothlingua activity" page logged in as "anna"
    When I time the opening of a meeting form
    And I open the meeting planner from player card "s1"
    Then the new meeting form should use "<zone>" with start "standard" and duration 30
    When I open meeting settings from "<preferences>" using "<settings>"
    Then the field "<hour>" matches value ""
    And the field "<minute>" matches value ""
    And the field "<duration>" matches value ""
    And the Moodle meeting region "form.mform" should omit untranslated strings and "<other>"
    When I set the field "<hour>" to "00"
    And I set the field "<minute>" to "00"
    And I press "<save>"
    And I am on the "Fieldwork" "smoothlingua activity" page
    And I time the opening of a meeting form
    And I open the meeting planner from player card "s1"
    Then the new meeting form should use "<zone>" with start "00:00" and duration 30
    When I open meeting settings from "<preferences>" using "<settings>"
    Then the field "<hour>" matches value "00"
    And the field "<minute>" matches value "00"
    When I set the field "<hour>" to ""
    And I set the field "<minute>" to ""
    And I set the field "<duration>" to "61"
    And I press "<save>"
    And I am on the "Fieldwork" "smoothlingua activity" page
    And I time the opening of a meeting form
    And I open the meeting planner from player card "s1"
    Then the new meeting form should use "<zone>" with start "standard" and duration 61
    When I open meeting settings from "<preferences>" using "<settings>"
    And I set the field "<hour>" to "09"
    And I set the field "<minute>" to "17"
    And I press "<save>"
    And I am on the "Fieldwork" "smoothlingua activity" page
    And I time the opening of a meeting form
    And I open the meeting planner from player card "s1"
    Then the new meeting form should use "<zone>" with start "09:17" and duration 61
    When I enter a meeting 7 days from today at "12:00" UTC in "<zone>" for 43 minutes
    And I press "<propose>"
    And I remember the meeting address as "profile meeting"
    And I open meeting settings from "<preferences>" using "<settings>"
    Then the field "<hour>" matches value "09"
    And the field "<minute>" matches value "17"
    And the field "<duration>" matches value "61"
    When I log out
    And I log in as "boris"
    And I visit the remembered meeting address "profile meeting"
    And I confirm the meeting action "Accept time"
    Then the current meeting interval should be 7 days from today at "12:00" for 43 minutes
    When I remember the displayed meeting interval
    And I open the Moodle calendar day 7 days from today
    Then the calendar day should show 1 SmoothLingua meeting events
    When I remember the Moodle calendar event "SmoothLingua meeting" as "before profile change"
    And I log out
    And I log in as "anna"
    And I open meeting settings from "<preferences>" using "<settings>"
    And I set the field "<hour>" to "18"
    And I set the field "<minute>" to "42"
    And I set the field "<duration>" to ""
    And I press "<save>"
    And I am on the "Riverwork" "smoothlingua activity" page
    And I time the opening of a meeting form
    And I open the meeting planner from player card "s2"
    Then the new meeting form should use "<zone>" with start "18:42" and duration 30
    When I follow "<preferences>" in the user menu
    And I follow "<edit>"
    And I set the field "timezone" to "<newzone>"
    And I press "<update>"
    And I am on the "Riverwork" "smoothlingua activity" page
    And I time the opening of a meeting form
    And I open the meeting planner from player card "s2"
    Then the new meeting form should use "<newzone>" with start "18:42" and duration 30
    When I log out
    And I log in as "boris"
    And I open My meetings in course "K"
    Then the meeting list should retain the displayed meeting interval
    When I open meeting row "profile meeting"
    Then the current meeting interval should be 7 days from today at "12:00" for 43 minutes
    And the meeting history should retain the displayed meeting interval
    When I open the Moodle calendar day 7 days from today
    Then the calendar day should show 1 SmoothLingua meeting events
    And the Moodle calendar event "SmoothLingua meeting" should match "before profile change"

    Examples:
      | lang | zone | preferences | settings                 | hour       | minute       | duration                   | other                    | save         | propose        | edit         | newzone        | update         |
      | en   | UTC  | Preferences | Default meeting settings | Start hour | Start minute | Meeting duration (minutes) | Длительность встречи (мин) | Save changes | Propose a time | Edit profile | Asia/Kathmandu | Update profile |

    @sl_meeting_ru
    Examples:
      | lang | zone           | preferences | settings                      | hour        | minute        | duration                 | other                      | save      | propose           | edit                     | newzone | update           |
      | ru   | Asia/Kathmandu | Настройки   | Настройки встреч по умолчанию | Часы начала | Минуты начала | Длительность встречи (мин) | Meeting duration (minutes) | Сохранить | Предложить время | Редактировать информацию | UTC     | Обновить профиль |

  @javascript @sl_meeting_defaults
  Scenario: M02 Only new interval commands use the active participant's preferences
    Given the following "users" exist:
      | username | firstname | lastname | idnumber  | lang   | timezone |
      | anna     | Anna      | Moss     | learner-a | en     | UTC      |
      | boris    | Boris     | Moss     | learner-b | en     | UTC      |
    And the following "course enrolments" exist:
      | user  | course | role    |
      | anna  | K      | student |
      | boris | K      | student |
    And the following "group members" exist:
      | user  | group |
      | anna  | P     |
      | boris | P     |
    And the following SmoothLingua lesson "Riverwork" is published in "K":
      | id | parent | type     | title      | page  |
      | s2 |        | speaking | River task | river |
    And the SmoothLingua lesson "Riverwork" has group mode "Visible groups"
    And I log in as "teacher"
    And I open the SmoothLingua "speech" assignments page for "K"
    And I set the field "Select Field task" to "1"
    And I set the field "Select River task" to "1"
    And I preview SmoothLingua "Replace groups" in "Pair" mode for "Cedar pair"
    And I press "Apply changes"
    And I log out
    And the following config values are set as admin:
      | message_provider_mod_smoothlingua_meetingnotification_enabled | popup | message |
    And I am on the "Fieldwork" "smoothlingua activity" page logged in as "anna"
    And I open meeting settings from "Preferences" using "Default meeting settings"
    And I set the field "Start hour" to "09"
    And I set the field "Start minute" to "17"
    And I set the field "Meeting duration (minutes)" to "61"
    And I press "Save changes"
    And I am on the "Fieldwork" "smoothlingua activity" page
    And I open the meeting planner from player card "s1"
    And I fill the meeting interval 7 days from today at "12:00" for 45 minutes
    And I press "Propose a time"
    And I remember the meeting address as "independent meeting"
    And I remember the current meeting proposal as "original interval"
    And I am on the "Riverwork" "smoothlingua activity" page
    And I open the meeting planner from player card "s2"
    When I open the join form for meeting "independent meeting"
    Then the "attach" meeting confirmation should have no interval controls
    When I press "Join this meeting"
    Then the current meeting interval should be 7 days from today at "12:00" for 45 minutes
    And the current meeting should show 1 links named "River task"
    When I log out
    And I log in as "boris"
    And I open meeting settings from "Preferences" using "Default meeting settings"
    Then the field "Start hour" matches value ""
    And the field "Start minute" matches value ""
    And the field "Meeting duration (minutes)" matches value ""
    When I set the field "Start hour" to "14"
    And I set the field "Start minute" to "38"
    And I set the field "Meeting duration (minutes)" to "76"
    And I press "Save changes"
    And I visit the remembered meeting address "independent meeting"
    And I time the opening of a meeting form
    And I follow "Propose another time"
    Then the new meeting form should use "UTC" with start "14:38" and duration 76
    When I fill the meeting interval -1 days from today at "14:30" for 55 minutes
    And I press "Propose another time"
    Then I should see "Choose a start time in the future."
    And the field "Local hour (24-hour clock)" matches value "14"
    And the field "Local minute" matches value "30"
    And the field "Duration in minutes" matches value "55"
    When I click on "Back" "link" in the "[role='main']" "css_element"
    Then the meeting address should match "independent meeting"
    And the current meeting proposal should match "original interval"
    And the current meeting interval should be 7 days from today at "12:00" for 45 minutes
    And current time votes should be accepted by "Anna Moss" and pending for "Boris Moss"
    And the meeting history should contain 1 proposals
    When I run the scheduled task "\mod_smoothlingua\task\dispatch_meeting_notices"
    And I run all adhoc tasks
    And I log out
    And I log in as "anna"
    Then Moodle should show 0 notifications with subject "New meeting time proposed"
    When I log out
    And I log in as "boris"
    And I visit the remembered meeting address "independent meeting"
    And I follow "Propose another time"
    And I fill the meeting interval 8 days from today at "14:30" for 55 minutes
    And I press "Propose another time"
    Then the current meeting proposal should differ from "original interval"
    And history proposal "original interval" should show "Replaced"
    When I run the scheduled task "\mod_smoothlingua\task\dispatch_meeting_notices"
    And I run all adhoc tasks
    And I log out
    And I log in as "anna"
    Then Moodle should show 1 notifications with subject "New meeting time proposed"
    When I visit the remembered meeting address "independent meeting"
    And I follow "Accept time"
    Then the "accept_time" meeting confirmation should have no interval controls
    And the current meeting interval should be 8 days from today at "14:30" for 55 minutes
    When I retain the meeting form as "accept replacement"
    And I press "Accept time"
    Then I should see "Confirmed" in the "[data-meeting-current]" "css_element"
    When I submit the retained meeting form "accept replacement"
    And I run the scheduled task "\mod_smoothlingua\task\dispatch_meeting_notices"
    And I run all adhoc tasks
    And I run the scheduled task "\mod_smoothlingua\task\dispatch_meeting_notices"
    And I run all adhoc tasks
    Then Moodle should show 1 notifications with subject "Meeting time confirmed"
    When I open the Moodle calendar day 8 days from today
    Then the calendar day should show 1 SmoothLingua meeting events
    When I visit the remembered meeting address "independent meeting"
    And I time the opening of a meeting form
    And I follow "Reschedule"
    Then the new meeting form should use "UTC" with start "09:17" and duration 61
    And the current meeting interval should be 8 days from today at "14:30" for 55 minutes
    And the meeting history should contain 2 proposals
    When I log out
    And I log in as "boris"
    And I open the Moodle calendar day 8 days from today
    Then the calendar day should show 1 SmoothLingua meeting events
    And Moodle should show 1 notifications with subject "Meeting time confirmed"
