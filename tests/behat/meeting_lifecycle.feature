@mod @mod_smoothlingua @mod_smoothlingua_meeting
Feature: SmoothLingua meetings follow assignments, published lessons and personal access

  Background:
    Given the following "courses" exist:
      | shortname | fullname            | format | numsections |
      | K         | Scheduling course K | topics | 3           |
    And the following "users" exist:
      | username | firstname | lastname | idnumber | timezone |
      | anna     | Anna      | Moss     | learner-a | UTC     |
      | boris    | Boris     | Moss     | learner-b | UTC     |
      | vera     | Vera      | Moss     | learner-v | UTC     |
      | gleb     | Gleb      | Moss     | learner-g | UTC     |
      | outsider | Nina      | Moss     | learner-o | UTC     |
      | teacher  | Ellis     | Moss     | teacher-e | UTC     |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | anna     | K      | student        |
      | boris    | K      | student        |
      | vera     | K      | student        |
      | gleb     | K      | student        |
      | outsider | K      | student        |
      | teacher  | K      | editingteacher |
    And the following "groups" exist:
      | idnumber | name       | course |
      | P        | Cedar pair | K      |
      | T        | Elm trio   | K      |
    And the following "group members" exist:
      | user  | group |
      | anna  | P     |
      | boris | P     |
      | anna  | T     |
      | boris | T     |
      | vera  | T     |

  @javascript
  Scenario: C01 Rotating roles keeps the confirmed meeting and the original personal event
    Given the following SmoothLingua lesson "Fieldwork" is published in "K":
      | id    | parent | type     | title       | page |
      | v     |        | variants | Field paths | field |
      | north | v      | variant  | North       | field |
      | ns    | north  | speaking | North talk  | field |
      | south | v      | variant  | South       | field |
      | ss    | south  | speaking | South talk  | field |
    And the SmoothLingua lesson "Fieldwork" has group mode "Visible groups"
    And I log in as "teacher"
    And I open the SmoothLingua "speech" assignments page for "K"
    And I set the field "Select Field paths" to "1"
    And I set the field "Swap roles" to "1"
    And I preview SmoothLingua "Replace groups" in "Pair" mode for "Cedar pair"
    And I press "Apply changes"
    And I log out
    And I am on the "Fieldwork" "smoothlingua activity" page logged in as "anna"
    And I open the meeting planner from player card "v"
    And I fill the meeting interval 7 days from today at "12:00" for 45 minutes
    And I press "Propose a time"
    And I remember the meeting address as "field meeting"
    And I log out
    And I log in as "boris"
    And I visit the remembered meeting address "field meeting"
    And I follow "Accept time"
    And I press "Accept time"
    And I remember the current meeting proposal as "original"
    And I remember the history vote text for proposal "original"
    And I open the Moodle calendar day 7 days from today
    And the calendar day should show 1 SmoothLingua meeting events
    And I remember the Moodle calendar event "SmoothLingua meeting" as "Boris original"
    And I am on the "Fieldwork" "smoothlingua activity" page
    And I choose the SmoothLingua composition "Cedar pair"
    And I remember the player speaking branch with source "ns" or "ss" as "Boris first"
    And I open the remembered player speaking branch "Boris first"
    And I remember the speaking address as "Boris first chat"
    And I send the speaking text "Boris completes his first branch"
    And I press speaking "Done"
    And I start a separate speaking session "anna" as "anna" for "Anna Moss"
    And I am on the "Fieldwork" "smoothlingua activity" page
    And I choose the SmoothLingua composition "Cedar pair"
    And I remember the player speaking branch with source "ns" or "ss" as "Anna first"
    And I open the remembered player speaking branch "Anna first"
    And I remember the speaking address as "Anna first chat"
    And speaking addresses "Anna first chat" and "Boris first chat" should have different "nodeid"
    And I send the speaking text "Anna completes her first branch"
    And I press speaking "Done"
    And I press speaking "Swap roles"
    When I switch to speaking session "original" for "Boris Moss"
    And I press speaking "Swap roles"
    Then the speaking chat should show "Pass 2 of 2" as its "pass"
    When I am on the "Fieldwork" "smoothlingua activity" page
    And I choose the assigned meeting branch "Cedar pair" if displayed
    And I remember the player speaking branch with source "ns" or "ss" as "Boris next"
    And I open the remembered player speaking branch "Boris next"
    And I remember the speaking address as "Boris second chat"
    Then speaking addresses "Boris second chat" and "Anna first chat" should have identical "nodeid"
    And the speaking chat should show "Pass 2 of 2" as its "pass"
    When I switch to speaking session "anna" for "Anna Moss"
    And I am on the "Fieldwork" "smoothlingua activity" page
    And I choose the assigned meeting branch "Cedar pair" if displayed
    And I remember the player speaking branch with source "ns" or "ss" as "Anna next"
    And I open the remembered player speaking branch "Anna next"
    And I remember the speaking address as "Anna second chat"
    Then speaking addresses "Anna second chat" and "Boris first chat" should have identical "nodeid"
    And the speaking chat should show "Pass 2 of 2" as its "pass"
    When I am on the "Fieldwork" "smoothlingua activity" page
    And I open the meeting planner from player card "v"
    Then the meeting address should match "field meeting"
    And the current meeting proposal should match "original"
    And the current meeting interval should be 7 days from today at "12:00" for 45 minutes
    And the history vote text for proposal "original" should be unchanged
    And current time votes should be accepted by "Anna Moss|Boris Moss" and pending for ""
    And "Accept time" "link" should not exist
    And the meeting history should contain 1 proposals
    When I switch to speaking session "original" for "Boris Moss"
    And I open the Moodle calendar day 7 days from today
    Then the calendar day should show 1 SmoothLingua meeting events
    And the Moodle calendar event "SmoothLingua meeting" should match "Boris original"

  @javascript
  Scenario: C02 A changed trio requires three new votes on the same meeting
    Given the following SmoothLingua lesson "Roundtable" is published in "K":
      | id | parent | type     | title         | page |
      | s1 |        | speaking | Opening round | field |
    And the SmoothLingua lesson "Roundtable" has group mode "Visible groups"
    And I log in as "teacher"
    And I open the SmoothLingua "speech" assignments page for "K"
    And I set the field "Select Opening round" to "1"
    And I preview SmoothLingua "Replace groups" in "Group" mode for "Elm trio"
    And I press "Apply changes"
    And I log out
    And I am on the "Roundtable" "smoothlingua activity" page logged in as "anna"
    And I open the meeting planner from player card "s1"
    And I fill the meeting interval 7 days from today at "12:00" for 45 minutes
    And I press "Propose a time"
    And I remember the meeting address as "roundtable meeting"
    And I log out
    And I log in as "vera"
    And I visit the remembered meeting address "roundtable meeting"
    And I follow "Accept time"
    And I press "Accept time"
    And I log out
    And I log in as "boris"
    And I visit the remembered meeting address "roundtable meeting"
    And I follow "Accept time"
    And I press "Accept time"
    And I remember the current meeting proposal as "former trio"
    And I remember the history vote text for proposal "former trio"
    And I open the Moodle calendar day 7 days from today
    And the calendar day should show 1 SmoothLingua meeting events
    And I start a separate speaking session "anna" as "anna" for "Anna Moss"
    And I visit the remembered meeting address "roundtable meeting"
    And I follow "Request cancellation"
    And I press "Request cancellation"
    And I switch to speaking session "original" for "Boris Moss"
    And I visit the remembered meeting address "roundtable meeting"
    And I follow "Confirm cancellation"
    And I retain the meeting form as "obsolete cancellation"
    When I replace "vera" with "gleb" in meeting group "T" in "K"
    Then submitting retained meeting form "obsolete cancellation" should deny access without revealing "Opening round|12:45 PM"
    When I run all adhoc tasks
    And I open the Moodle calendar day 7 days from today
    Then the calendar day should show 0 SmoothLingua meeting events
    When I switch to speaking session "anna" for "Anna Moss"
    And I open the Moodle calendar day 7 days from today
    Then the calendar day should show 0 SmoothLingua meeting events
    When I log out
    And I log in as "vera"
    And I open the Moodle calendar day 7 days from today
    Then the calendar day should show 0 SmoothLingua meeting events
    When I log out
    And I log in as "teacher"
    And I open the SmoothLingua "speech" assignments page for "K"
    And I set the field "Select Opening round" to "1"
    And I preview SmoothLingua "Replace groups" in "Group" mode for "Elm trio"
    And I press "Apply changes"
    And I run all adhoc tasks
    And I run the scheduled task "\mod_smoothlingua\task\sweep_meetings"
    And I run all adhoc tasks
    And I log out
    And I log in as "anna"
    And I visit the remembered meeting address "roundtable meeting"
    Then the meeting address should match "roundtable meeting"
    And the current meeting proposal should differ from "former trio"
    And the meeting history should contain 2 proposals
    And the current meeting interval should be 7 days from today at "12:00" for 45 minutes
    And the history vote text for proposal "former trio" should be unchanged
    And I should see "Awaiting confirmation of the new time" in the "[data-meeting-current]" "css_element"
    And current time votes should be accepted by "" and pending for "Anna Moss|Boris Moss|Gleb Moss"
    And I should not see "Vera Moss" in the "[data-meeting-current]" "css_element"
    And I should see "Vera Moss" in the "[data-meeting-history]" "css_element"
    And I should see "Cancellation request replaced" in the "[data-meeting-history]" "css_element"
    And history "former trio" cancellation votes should be accepted by "Anna Moss" and pending for "Boris Moss|Vera Moss"
    And I should see "Group membership changed" in the "[data-meeting-history]" "css_element"
    When I log out
    And I log in as "vera"
    Then the meeting address "roundtable meeting" should show denial "This meeting or planning action is unavailable." without revealing "Opening round|12:45 PM"
    When I log out
    And I log in as "gleb"
    And I visit the remembered meeting address "roundtable meeting"
    And I follow "Accept time"
    And I press "Accept time"
    Then current time votes should be accepted by "Gleb Moss" and pending for "Anna Moss|Boris Moss"
    When I log out
    And I log in as "anna"
    And I visit the remembered meeting address "roundtable meeting"
    And I follow "Accept time"
    And I press "Accept time"
    Then current time votes should be accepted by "Anna Moss|Gleb Moss" and pending for "Boris Moss"
    When I switch to speaking session "original" for "Boris Moss"
    And I visit the remembered meeting address "roundtable meeting"
    And I follow "Accept time"
    And I press "Accept time"
    Then I should see "Confirmed" in the "[data-meeting-current]" "css_element"
    And current time votes should be accepted by "Anna Moss|Boris Moss|Gleb Moss" and pending for ""
    And the current meeting proposal should differ from "former trio"
    And the meeting history should contain 2 proposals
    And the current meeting interval should be 7 days from today at "12:00" for 45 minutes
    And the history vote text for proposal "former trio" should be unchanged
    When I open the Moodle calendar day 7 days from today
    Then the calendar day should show 1 SmoothLingua meeting events

  Scenario: C03 A republished stable goal survives until the last assignment is removed
    Given the following "activities" exist:
      | activity   | name       | course | idnumber | section |
      | subsection | River unit | K      | river    | 2       |
    And the following SmoothLingua lesson "Fieldwork" is published in "K":
      | id | parent | type     | title         | page |
      | s1 |        | speaking | Original task | field |
    And the following SmoothLingua lesson "Riverwork" is published in "K":
      | id | parent | type     | title      | page |
      | s3 |        | speaking | River task | river |
    And the SmoothLingua lesson "Riverwork" is moved to Moodle section "river"
    And the SmoothLingua lesson "Fieldwork" has group mode "Visible groups"
    And the SmoothLingua lesson "Riverwork" has group mode "Visible groups"
    And I log in as "teacher"
    And I open the SmoothLingua "speech" assignments page for "K"
    And I set the field "Select Original task" to "1"
    And I set the field "Select River task" to "1"
    And I preview SmoothLingua "Replace groups" in "Pair" mode for "Cedar pair"
    And I press "Apply changes"
    And I log out
    And I am on the "Fieldwork" "smoothlingua activity" page logged in as "anna"
    And I open the meeting planner from player card "s1"
    And I fill the meeting interval 7 days from today at "12:00" for 45 minutes
    And I press "Propose a time"
    And I remember the meeting address as "two lessons"
    And I am on the "Riverwork" "smoothlingua activity" page
    And I open the meeting planner from player card "s3"
    And I open the join form for meeting "two lessons"
    And I press "Join this meeting"
    And I log out
    And I log in as "boris"
    And I visit the remembered meeting address "two lessons"
    And I follow "Accept time"
    And I press "Accept time"
    And I remember the current meeting proposal as "before publication"
    And I remember the history vote text for proposal "before publication"
    When the following SmoothLingua lesson "Fieldwork" is published in "K":
      | id | parent | type     | title        | page |
      | s1 |        | speaking | Revised task | field |
    And I run all adhoc tasks
    And I visit the remembered meeting address "two lessons"
    Then the current meeting proposal should match "before publication"
    And the current meeting interval should be 7 days from today at "12:00" for 45 minutes
    And the history vote text for proposal "before publication" should be unchanged
    And current time votes should be accepted by "Anna Moss|Boris Moss" and pending for ""
    And "Original task" "link" should not exist
    When I follow "Revised task"
    Then I should see "Revised task" in the "[data-sl-node-source='s1']" "css_element"
    When I log out
    And I log in as "teacher"
    And I open the SmoothLingua "speech" assignments page for "K"
    And I set the field "Select Revised task" to "1"
    And I preview SmoothLingua "Remove groups" in "Pair" mode for "Cedar pair"
    And I set the field "Leave Revised task waiting for a group" to "1"
    And I press "Review waiting choices"
    And I press "Apply changes"
    And I log out
    And I log in as "boris"
    And I visit the remembered meeting address "two lessons"
    Then the current meeting proposal should match "before publication"
    And the current meeting interval should be 7 days from today at "12:00" for 45 minutes
    And the history vote text for proposal "before publication" should be unchanged
    And current time votes should be accepted by "Anna Moss|Boris Moss" and pending for ""
    And "River task" "link" should exist
    And "Revised task" "link" should not exist
    When I open the Moodle calendar day 7 days from today
    Then the calendar day should show 1 SmoothLingua meeting events
    And "Open lesson" "link" should exist in the "[data-event-component='mod_smoothlingua']" "css_element"
    When I log out
    And I log in as "teacher"
    And I open the SmoothLingua "speech" assignments page for "K"
    And I set the field "Select River task" to "1"
    And I preview SmoothLingua "Remove groups" in "Pair" mode for "Cedar pair"
    And I set the field "Leave River task waiting for a group" to "1"
    And I press "Review waiting choices"
    And I press "Apply changes"
    And I run all adhoc tasks
    And I log out
    And I log in as "boris"
    Then the meeting address "two lessons" should show denial "This meeting or planning action is unavailable." without revealing "River task|12:45 PM"
    When I open My meetings in course "K"
    Then the meeting page should omit the address "two lessons"
    And I should see "No meetings are available in this section."
    When I open the Moodle calendar day 7 days from today
    Then the calendar day should show 0 SmoothLingua meeting events
    When I log out
    And I log in as "teacher"
    And I open the SmoothLingua "speech" assignments page for "K"
    And I set the field "Select River task" to "1"
    And I preview SmoothLingua "Replace groups" in "Pair" mode for "Cedar pair"
    And I press "Apply changes"
    And I run all adhoc tasks
    And I log out
    And I am on the "Riverwork" "smoothlingua activity" page logged in as "boris"
    And I open the meeting planner from player card "s3"
    Then "Propose a time" "button" should exist
    And the meeting address "two lessons" should show denial "This meeting or planning action is unavailable." without revealing "River task|12:45 PM"

  Scenario: C04 Deleting a subsection and its remaining lesson clears future and past projections
    Given the following "activities" exist:
      | activity   | name       | course | idnumber | section |
      | subsection | River unit | K      | river    | 2       |
    And the following SmoothLingua lesson "Fieldwork" is published in "K":
      | id | parent | type     | title      | page |
      | s1 |        | speaking | Field task | field |
    And the following SmoothLingua lesson "Riverwork" is published in "K":
      | id | parent | type     | title      | page |
      | s3 |        | speaking | River task | river |
    And the SmoothLingua lesson "Riverwork" is moved to Moodle section "river"
    And the SmoothLingua lesson "Fieldwork" has group mode "Visible groups"
    And the SmoothLingua lesson "Riverwork" has group mode "Visible groups"
    And "anna" has a personal calendar event "Own reminder" in 8 days
    And I log in as "teacher"
    And I open the SmoothLingua "speech" assignments page for "K"
    And I set the field "Select Field task" to "1"
    And I set the field "Select River task" to "1"
    And I preview SmoothLingua "Replace groups" in "Pair" mode for "Cedar pair"
    And I press "Apply changes"
    And I log out
    And I am on the "Fieldwork" "smoothlingua activity" page logged in as "anna"
    And I open the meeting planner from player card "s1"
    And I fill the meeting interval 7 days from today at "12:00" for 45 minutes
    And I press "Propose a time"
    And I remember the meeting address as "past meeting"
    And I am on the "Riverwork" "smoothlingua activity" page
    And I open the meeting planner from player card "s3"
    And I open the join form for meeting "past meeting"
    And I press "Join this meeting"
    And I log out
    And I log in as "boris"
    And I visit the remembered meeting address "past meeting"
    And I follow "Accept time"
    And I press "Accept time"
    And I move the meeting start at "past meeting" into the past before reconciliation
    And I open My meetings in course "K"
    And I follow "History"
    And I open meeting row "past meeting"
    And "Riverwork" "link" should exist in the "[data-meeting-current]" "css_element"
    And I log out
    And I am on the "Fieldwork" "smoothlingua activity" page logged in as "anna"
    And I open the meeting planner from player card "s1"
    And I fill the meeting interval 8 days from today at "14:00" for 30 minutes
    And I press "Propose a time"
    And I remember the meeting address as "future meeting"
    And the meeting addresses "past meeting" and "future meeting" should have different "meetingid"
    And I am on the "Riverwork" "smoothlingua activity" page
    And I open the meeting planner from player card "s3"
    And I open the join form for meeting "future meeting"
    And I press "Join this meeting"
    And I log out
    And I log in as "boris"
    And I visit the remembered meeting address "future meeting"
    And I follow "Accept time"
    And I press "Accept time"
    And I log out
    And I log in as "anna"
    And I open the Moodle calendar day -1 days from today
    And the calendar day should show 1 SmoothLingua meeting events
    And "Open lesson: Riverwork" "link" should exist
    And I open the Moodle calendar day 8 days from today
    And the calendar day should show 1 SmoothLingua meeting events
    And "Open lesson: Riverwork" "link" should exist
    When I delete the Moodle meeting source "River unit" of type "subsection" in "K"
    And I run all adhoc tasks
    And I visit the remembered meeting address "past meeting"
    Then "Fieldwork" "link" should exist in the "[data-meeting-current]" "css_element"
    And "Riverwork" "link" should not exist in the "[data-meeting-current]" "css_element"
    When I visit the remembered meeting address "future meeting"
    Then "Fieldwork" "link" should exist in the "[data-meeting-current]" "css_element"
    And "Riverwork" "link" should not exist in the "[data-meeting-current]" "css_element"
    When I open the Moodle calendar day -1 days from today
    Then the calendar day should show 1 SmoothLingua meeting events
    And the Moodle calendar should show "Open lesson" opening lesson "Fieldwork" in "K"
    And "Open lesson: Riverwork" "link" should not exist
    When I open the Moodle calendar day 8 days from today
    Then the calendar day should show 1 SmoothLingua meeting events
    And the Moodle calendar should show "Open lesson" opening lesson "Fieldwork" in "K"
    And "Open lesson: Riverwork" "link" should not exist
    When I delete the Moodle meeting source "Fieldwork" of type "smoothlingua" in "K"
    And I run all adhoc tasks
    Then the meeting address "past meeting" should show denial "This meeting or planning action is unavailable." without revealing "Field task|12:45 PM"
    And the meeting address "future meeting" should show denial "This meeting or planning action is unavailable." without revealing "Field task|2:30 PM"
    When I open the Moodle calendar day -1 days from today
    Then the calendar day should show 0 SmoothLingua meeting events
    When I open the Moodle calendar day 8 days from today
    Then the calendar day should show 0 SmoothLingua meeting events
    And I should see "Own reminder" in the "[data-view='day'][data-region='day']" "css_element"

  @javascript
  Scenario: C05 Personal Moodle event links follow access by lesson without losing the confirmed time
    Given the following "activities" exist:
      | activity   | name       | course | idnumber | section |
      | subsection | River unit | K      | river    | 2       |
    And the following SmoothLingua lesson "Fieldwork" is published in "K":
      | id | parent | type     | title       | page |
      | s1 |        | speaking | Field task  | field |
      | s2 |        | speaking | Second task | field |
    And the following SmoothLingua lesson "Riverwork" is published in "K":
      | id | parent | type     | title      | page |
      | s3 |        | speaking | River task | river |
    And the SmoothLingua lesson "Riverwork" is moved to Moodle section "river"
    And the SmoothLingua lesson "Fieldwork" has group mode "Visible groups"
    And the SmoothLingua lesson "Riverwork" has group mode "Visible groups"
    And the following "groups" exist:
      | idnumber | name       | course |
      | visible-a | Media lab | K     |
    And the following "group members" exist:
      | user | group     |
      | anna | visible-a |
    And I log in as "teacher"
    And I open the SmoothLingua "speech" assignments page for "K"
    And I set the field "Select Field task" to "1"
    And I set the field "Select Second task" to "1"
    And I set the field "Select River task" to "1"
    And I preview SmoothLingua "Replace groups" in "Pair" mode for "Cedar pair"
    And I press "Apply changes"
    And I log out
    And I am on the "Fieldwork" "smoothlingua activity" page logged in as "anna"
    And I open the meeting planner from player card "s1"
    And I fill the meeting interval 7 days from today at "12:00" for 45 minutes
    And I press "Propose a time"
    And I remember the meeting address as "calendar meeting"
    And I log out
    And I log in as "boris"
    And I visit the remembered meeting address "calendar meeting"
    And I follow "Accept time"
    And I press "Accept time"
    And I remember the current meeting proposal as "original pair"
    And I remember the history vote text for proposal "original pair"
    And I open the Moodle calendar day 7 days from today
    And I remember the Moodle calendar event "SmoothLingua meeting" as "Boris event"
    And I log out
    And I log in as "anna"
    When I open the Moodle calendar month 7 days from today
    And I click on "SmoothLingua meeting" "link" in the ".calendarwrapper[data-view='month']" "css_element"
    Then I should see "Open lesson" in the "[data-region='summary-modal-container']" "css_element"
    And ".modal.show [data-action='edit']" "css_element" should not exist
    And ".modal.show [data-action='delete']" "css_element" should not exist
    And the Moodle calendar should show "Open lesson" opening lesson "Fieldwork" in "K"
    And I remember the Moodle calendar event "SmoothLingua meeting" as "Anna event"
    When I click on "Open lesson" "link" in the "[data-region='summary-modal-container']" "css_element"
    Then the Moodle calendar lesson address should open lesson "Fieldwork" in "K"
    When I open the meeting planner from player card "s2"
    And I open the join form for meeting "calendar meeting"
    And I press "Join this meeting"
    And I am on the "Riverwork" "smoothlingua activity" page
    And I open the meeting planner from player card "s3"
    And I open the join form for meeting "calendar meeting"
    And I press "Join this meeting"
    Then the current meeting proposal should match "original pair"
    And the current meeting interval should be 7 days from today at "12:00" for 45 minutes
    And the history vote text for proposal "original pair" should be unchanged
    And current time votes should be accepted by "Anna Moss|Boris Moss" and pending for ""
    When I open the Moodle calendar month 7 days from today
    And I click on "SmoothLingua meeting" "link" in the ".calendarwrapper[data-view='month']" "css_element"
    Then the Moodle calendar event "SmoothLingua meeting" should match "Anna event"
    And the Moodle calendar should show "Open lesson: Fieldwork" opening lesson "Fieldwork" in "K"
    And the Moodle calendar should show "Open lesson: Riverwork" opening lesson "Riverwork" in "K"
    And the Moodle calendar event should have 2 lesson links
    When I follow "Meeting details"
    Then the meeting address should match "calendar meeting"
    And the current meeting proposal should match "original pair"
    And the current meeting interval should be 7 days from today at "12:00" for 45 minutes
    And the history vote text for proposal "original pair" should be unchanged
    And current time votes should be accepted by "Anna Moss|Boris Moss" and pending for ""
    When I log out
    And I am on the "Riverwork" "smoothlingua activity editing" page logged in as "teacher"
    And I expand all fieldsets
    And I click on "Add restriction..." "button"
    And I click on "Group" "button" in the "Add restriction..." "dialogue"
    And I select "Media lab" in the Moodle meeting group restriction
    And I click on ".availability-item .availability-eye img" "css_element"
    And I press "Save and return to course"
    And I run all adhoc tasks
    And I log out
    And I log in as "boris"
    And I open the Moodle calendar day 7 days from today
    Then the calendar day should show 1 SmoothLingua meeting events
    And the Moodle calendar event "SmoothLingua meeting" should match "Boris event"
    And the Moodle calendar should show "Open lesson" opening lesson "Fieldwork" in "K"
    And the Moodle calendar event should have 1 lesson links
    And I should not see "Riverwork" in the "[data-event-component='mod_smoothlingua']" "css_element"
    When I log out
    And I log in as "anna"
    And I open the Moodle calendar day 7 days from today
    Then the Moodle calendar event should have 2 lesson links
    And the Moodle calendar should show "Open lesson: Riverwork" opening lesson "Riverwork" in "K"
    When I log out
    And I am on the "Fieldwork" "smoothlingua activity editing" page logged in as "teacher"
    And I expand all fieldsets
    And I click on "Add restriction..." "button"
    And I click on "Group" "button" in the "Add restriction..." "dialogue"
    And I select "Media lab" in the Moodle meeting group restriction
    And I click on ".availability-item .availability-eye img" "css_element"
    And I press "Save and return to course"
    And I run all adhoc tasks
    And I log out
    And I log in as "boris"
    Then the meeting address "calendar meeting" should show denial "This meeting or planning action is unavailable." without revealing "Field task|River task|12:45 PM"
    When I open the Moodle calendar day 7 days from today
    Then the calendar day should show 0 SmoothLingua meeting events
    When I log out
    And I am on the "Fieldwork" "smoothlingua activity editing" page logged in as "teacher"
    And I expand all fieldsets
    And I click on ".availability-item .availability-delete" "css_element"
    And I press "Save and return to course"
    And I run all adhoc tasks
    And I log out
    And I log in as "boris"
    And I open the Moodle calendar day 7 days from today
    Then the calendar day should show 1 SmoothLingua meeting events
    And the Moodle calendar should show "Open lesson" opening lesson "Fieldwork" in "K"
    When I follow "Meeting details"
    Then the meeting address should match "calendar meeting"
    And the current meeting proposal should match "original pair"
    And the current meeting interval should be 7 days from today at "12:00" for 45 minutes
    And the history vote text for proposal "original pair" should be unchanged
    And current time votes should be accepted by "Anna Moss|Boris Moss" and pending for ""
