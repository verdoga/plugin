@mod @mod_smoothlingua @mod_smoothlingua_meeting
Feature: SmoothLingua meetings use Moodle notifications, accessible forms and personal calendars

  Background:
    Given the following "courses" exist:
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

  Scenario: D02 Moodle preserves a rejected Berlin local time and requires a choice for the repeated hour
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
    And I open the meeting planner from player card "s1"
    Then I should see "Europe/Berlin"
    When I enter the Berlin meeting time on the last Sunday of "March" next year
    And I press "Propose a time"
    Then I should see "This local time does not exist in your time zone."
    And the Berlin meeting form should retain the last Sunday of "March" next year
    When I enter the Berlin meeting time on the last Sunday of "October" next year
    And I press "Propose a time"
    Then I should see "This local time occurs twice. Choose the UTC offset."
    And the meeting offset choices should be "UTC+02:00" and "UTC+01:00"
    And the Berlin meeting form should retain the last Sunday of "October" next year
    When I set the field "UTC offset for this local time" to "UTC+01:00"
    And I press "Propose a time"
    And I remember the meeting address as "second Berlin hour"
    Then the current meeting time should show "2:30 AM" to "3:15 AM" in "Europe/Berlin"
    When I log out
    And I log in as "boris"
    And I visit the remembered meeting address "second Berlin hour"
    Then the current meeting time should show "1:30 AM" to "2:15 AM" in "UTC"
    When I follow "Accept time"
    And I press "Accept time"
    Then the current meeting time should show "1:30 AM" to "2:15 AM" in "UTC"
    When I log out
    And I log in as "anna"
    And I visit the remembered meeting address "second Berlin hour"
    Then the current meeting time should show "2:30 AM" to "3:15 AM" in "Europe/Berlin"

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
