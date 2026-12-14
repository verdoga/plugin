@mod @mod_smoothlingua @mod_smoothlingua_meeting
Feature: SmoothLingua meeting participants agree on time, replacements, and cancellation

  Background:
    Given the following "courses" exist:
      | shortname | fullname         | numsections |
      | K         | Agreement course | 2           |
    And the following "users" exist:
      | username | firstname | lastname | timezone |
      | anna     | Anna      | Finch    | UTC      |
      | boris    | Boris     | Finch    | UTC      |
      | vera     | Vera      | Finch    | UTC      |
      | teacher  | Taylor    | Finch    | UTC      |
    And the following "course enrolments" exist:
      | user    | course | role           |
      | anna    | K      | student        |
      | boris   | K      | student        |
      | vera    | K      | student        |
      | teacher | K      | editingteacher |
    And the following "groups" exist:
      | idnumber | name | course |
      | p        | Pair | K      |
      | t        | Trio | K      |
    And the following "group members" exist:
      | user  | group |
      | anna  | p     |
      | boris | p     |
      | anna  | t     |
      | boris | t     |
      | vera  | t     |
    And the following SmoothLingua lesson "Agreement workshop" is published in "K":
      | id | parent | type     | title         | page |
      | s1 |        | speaking | Speaking one  | talk |
      | s2 |        | speaking | Speaking two  | talk |
    And the SmoothLingua lesson "Agreement workshop" has group mode "Visible groups"

  Scenario: B01 Retained join forms preserve agreements and enforce one open meeting per goal
    Given the following SmoothLingua lesson "Evening workshop" is published in "K":
      | id  | parent | type     | title              | page |
      | s3  |        | speaking | Evening discussion | talk |
    And the SmoothLingua lesson "Evening workshop" is moved to Moodle section "2"
    And the SmoothLingua lesson "Evening workshop" has group mode "Visible groups"
    And I log in as "teacher"
    And I open the SmoothLingua "speech" assignments page for "K"
    And I set the field "Select Speaking one" to "1"
    And I preview SmoothLingua "Replace groups" in "Pair" mode for "Pair"
    And I press "Apply changes"
    And I open the SmoothLingua "speech" assignments page for "K"
    And I set the field "Select Speaking two" to "1"
    And I preview SmoothLingua "Replace groups" in "Pair" mode for "Pair"
    And I press "Apply changes"
    And I open the SmoothLingua "speech" assignments page for "K"
    And I set the field "Select Evening discussion" to "1"
    And I preview SmoothLingua "Replace groups" in "Pair" mode for "Pair"
    And I press "Apply changes"
    And I log out
    And I am on the "Agreement workshop" "smoothlingua activity" page logged in as "anna"
    And I open the meeting planner from player card "s1"
    And I fill the meeting interval 7 days from today at "12:00" for 45 minutes
    And I press "Propose a time"
    And I remember the meeting address as "first"
    And I remember the current meeting proposal as "original-time"
    And I confirm the meeting action "Request cancellation"
    And I remember the current meeting cancellation as "original-cancellation"
    And I am on the "Agreement workshop" "smoothlingua activity" page
    And I open the meeting planner from player card "s2"
    And I fill the meeting interval 8 days from today at "14:00" for 30 minutes
    And I press "Propose a time"
    And I remember the meeting address as "second"
    And I am on the "Evening workshop" "smoothlingua activity" page
    And I open the meeting planner from player card "s3"
    And I remember the meeting address as "evening-planner"
    And I open the join form for meeting "first"
    And I retain the meeting form as "join-first"
    And I visit the remembered meeting address "evening-planner"
    And I open the join form for meeting "second"
    And I retain the meeting form as "join-second"
    When I submit the retained meeting form "join-first"
    Then the meeting address should match "first"
    And the current meeting proposal should match "original-time"
    And the current meeting cancellation should match "original-cancellation"
    And the current meeting interval should be 7 days from today at "12:00" for 45 minutes
    And current time votes should be accepted by "Anna Finch" and pending for "Boris Finch"
    And current cancellation votes should be accepted by "Anna Finch" and pending for "Boris Finch"
    And the current meeting should show 1 links named "Evening workshop"
    When I submit the retained meeting form "join-first"
    Then the meeting address should match "first"
    And the current meeting should show 1 links named "Evening workshop"
    When I submit the retained meeting form "join-second"
    Then I should see "This activity is already linked to an open meeting."
    And the meeting address should match "first"
    And the current meeting should show 1 links named "Evening workshop"
    When I visit the remembered meeting address "second"
    Then the current meeting should show 0 links named "Evening workshop"
    When I visit the remembered meeting address "evening-planner"
    Then the meeting address should match "first"
    And the current meeting cancellation should match "original-cancellation"

  Scenario: B02 A participant who accepted can replace the proposal and retain the prior responses
    Given I log in as "teacher"
    And I open the SmoothLingua "speech" assignments page for "K"
    And I set the field "Select Speaking one" to "1"
    And I preview SmoothLingua "Replace groups" in "Group" mode for "Trio"
    And I press "Apply changes"
    And I log out
    And I am on the "Agreement workshop" "smoothlingua activity" page logged in as "anna"
    When I open the meeting planner from player card "s1"
    And I fill the meeting interval 7 days from today at "12:00" for 45 minutes
    And I press "Propose a time"
    And I remember the meeting address as "trio-meeting"
    And I remember the current meeting proposal as "first-time"
    Then current time votes should be accepted by "Anna Finch" and pending for "Boris Finch|Vera Finch"
    When I log out
    And I log in as "boris"
    And I visit the remembered meeting address "trio-meeting"
    And I confirm the meeting action "Accept time"
    Then I should see "Awaiting confirmation" in the "[data-meeting-current]" "css_element"
    And current time votes should be accepted by "Anna Finch|Boris Finch" and pending for "Vera Finch"
    When I remember the history vote text for proposal "first-time"
    And I click on "Propose another time" "link"
    And I fill the meeting interval 8 days from today at "14:00" for 30 minutes
    And I press "Propose another time"
    And I remember the current meeting proposal as "counterproposal"
    Then the meeting address should match "trio-meeting"
    And the current meeting proposal should differ from "first-time"
    And the current meeting interval should be 8 days from today at "14:00" for 30 minutes
    And I should see "Awaiting confirmation of the new time" in the "[data-meeting-current]" "css_element"
    And current time votes should be accepted by "Boris Finch" and pending for "Anna Finch|Vera Finch"
    And history "first-time" time votes should be accepted by "Anna Finch|Boris Finch" and pending for "Vera Finch"
    And the history vote text for proposal "first-time" should be unchanged
    And history proposal "first-time" should show "Replaced"
    And history proposal "first-time" should show "Different time proposed"
    And history proposal "first-time" should link to proposal "counterproposal"
    When I log out
    And I log in as "anna"
    And I visit the remembered meeting address "trio-meeting"
    And I confirm the meeting action "Accept time"
    Then current time votes should be accepted by "Anna Finch|Boris Finch" and pending for "Vera Finch"
    When I log out
    And I log in as "vera"
    And I visit the remembered meeting address "trio-meeting"
    And I confirm the meeting action "Accept time"
    Then I should see "Confirmed" in the "[data-meeting-current]" "css_element"
    And current time votes should be accepted by "Anna Finch|Boris Finch|Vera Finch" and pending for ""
    When I visit the remembered meeting address "trio-meeting"
    Then the current meeting proposal should match "counterproposal"
    And the meeting history should contain 2 proposals
    And "Accept time" "link" should not exist
    When I open the Moodle calendar day 8 days from today
    Then the calendar day should show 1 SmoothLingua meeting events

  @javascript
  Scenario: B03 A reschedule closes the retained cancellation form and replaces the calendar event
    Given I log in as "teacher"
    And I open the SmoothLingua "speech" assignments page for "K"
    And I set the field "Select Speaking one" to "1"
    And I preview SmoothLingua "Replace groups" in "Pair" mode for "Pair"
    And I press "Apply changes"
    And I log out
    And I am on the "Agreement workshop" "smoothlingua activity" page logged in as "anna"
    And I open the meeting planner from player card "s1"
    And I fill the meeting interval 7 days from today at "12:00" for 45 minutes
    And I press "Propose a time"
    And I remember the meeting address as "rescheduled-meeting"
    And I remember the current meeting proposal as "confirmed-time"
    And I confirm the meeting action "Request cancellation"
    And I log out
    And I log in as "boris"
    And I visit the remembered meeting address "rescheduled-meeting"
    And I confirm the meeting action "Accept time"
    And I open the Moodle calendar day 7 days from today
    Then the calendar day should show 1 SmoothLingua meeting events
    When I visit the remembered meeting address "rescheduled-meeting"
    And I click on "Confirm cancellation" "link"
    And I retain the meeting form as "final-cancellation"
    And I start a separate speaking session "rescheduler" as "anna" for "Anna Finch"
    And I visit the remembered meeting address "rescheduled-meeting"
    And I click on "Reschedule" "link"
    And I fill the meeting interval 8 days from today at "14:00" for 30 minutes
    And I press "Reschedule"
    Then the current meeting proposal should differ from "confirmed-time"
    And history proposal "confirmed-time" should show "Cancellation request replaced"
    And current time votes should be accepted by "Anna Finch" and pending for "Boris Finch"
    And "Confirm cancellation" "link" should not exist
    When I open the Moodle calendar day 7 days from today
    Then the calendar day should show 0 SmoothLingua meeting events
    When I switch to speaking session "original" for "Boris Finch"
    And I submit the retained meeting form "final-cancellation"
    Then I should see "The proposed time has changed."
    And the meeting address should match "rescheduled-meeting"
    And I should see "Awaiting confirmation of the new time" in the "[data-meeting-current]" "css_element"
    And history proposal "confirmed-time" should show "Cancellation request replaced"
    And current time votes should be accepted by "Anna Finch" and pending for "Boris Finch"
    When I confirm the meeting action "Accept time"
    Then the current meeting interval should be 8 days from today at "14:00" for 30 minutes
    And I should see "Confirmed" in the "[data-meeting-current]" "css_element"
    When I open the Moodle calendar day 8 days from today
    Then the calendar day should show 1 SmoothLingua meeting events
    When I open the Moodle calendar day 7 days from today
    Then the calendar day should show 0 SmoothLingua meeting events

  Scenario: B04 Confirming the time and agreeing to cancel require independent votes
    Given I log in as "teacher"
    And I open the SmoothLingua "speech" assignments page for "K"
    And I set the field "Select Speaking one" to "1"
    And I preview SmoothLingua "Replace groups" in "Pair" mode for "Pair"
    And I press "Apply changes"
    And I log out
    And I am on the "Agreement workshop" "smoothlingua activity" page logged in as "anna"
    And I open the meeting planner from player card "s1"
    And I remember the meeting address as "original-planner"
    And I fill the meeting interval 7 days from today at "12:00" for 45 minutes
    And I press "Propose a time"
    And I remember the meeting address as "cancelled-meeting"
    And I remember the current meeting proposal as "cancelled-time"
    When I confirm the meeting action "Request cancellation"
    And I remember the current meeting cancellation as "open-request"
    Then current time votes should be accepted by "Anna Finch" and pending for "Boris Finch"
    And current cancellation votes should be accepted by "Anna Finch" and pending for "Boris Finch"
    When I log out
    And I log in as "boris"
    And I visit the remembered meeting address "cancelled-meeting"
    And I click on "Request cancellation" "link"
    Then the current meeting cancellation should match "open-request"
    And current cancellation votes should be accepted by "Anna Finch" and pending for "Boris Finch"
    When I press "Request cancellation"
    Then the current meeting cancellation should match "open-request"
    And current cancellation votes should be accepted by "Anna Finch" and pending for "Boris Finch"
    When I confirm the meeting action "Accept time"
    Then I should see "Confirmed" in the "[data-meeting-current]" "css_element"
    And I should see "Cancellation pending" in the "[data-meeting-current]" "css_element"
    And current time votes should be accepted by "Anna Finch|Boris Finch" and pending for ""
    And current cancellation votes should be accepted by "Anna Finch" and pending for "Boris Finch"
    When I open the Moodle calendar day 7 days from today
    Then the calendar day should show 1 SmoothLingua meeting events
    When I visit the remembered meeting address "cancelled-meeting"
    And I confirm the meeting action "Confirm cancellation"
    Then I should see "Cancelled" in the "[data-meeting-current]" "css_element"
    And history proposal "cancelled-time" should show "Cancelled"
    And history proposal "cancelled-time" should show "Cancellation agreed"
    And history "cancelled-time" time votes should be accepted by "Anna Finch|Boris Finch" and pending for ""
    And history "cancelled-time" cancellation votes should be accepted by "Anna Finch|Boris Finch" and pending for ""
    When I open the Moodle calendar day 7 days from today
    Then the calendar day should show 0 SmoothLingua meeting events
    When I open My meetings in course "K"
    Then the meeting page should omit the address "cancelled-meeting"
    When I click on "History" "link"
    Then the meeting page should include the address "cancelled-meeting"
    When I visit the remembered meeting address "original-planner"
    And I fill the meeting interval 8 days from today at "14:00" for 30 minutes
    And I press "Propose a time"
    And I remember the meeting address as "replacement-meeting"
    Then the meeting addresses "cancelled-meeting" and "replacement-meeting" should have different "meetingid"

  Scenario: B05 An expired unconfirmed proposal stays current and accepts a new time on the same meeting
    Given the following config values are set as admin:
      | message_provider_mod_smoothlingua_meetingnotification_enabled | popup | message |
    And I log in as "teacher"
    And I open the SmoothLingua "speech" assignments page for "K"
    And I set the field "Select Speaking one" to "1"
    And I preview SmoothLingua "Replace groups" in "Pair" mode for "Pair"
    And I press "Apply changes"
    And I log out
    And I am on the "Agreement workshop" "smoothlingua activity" page logged in as "anna"
    And I open the meeting planner from player card "s1"
    And I remember the meeting address as "expiry-planner"
    And I fill the meeting interval 7 days from today at "12:00" for 45 minutes
    And I press "Propose a time"
    And I remember the meeting address as "expiry-meeting"
    And I remember the current meeting proposal as "expired-time"
    And I run the scheduled task "\mod_smoothlingua\task\dispatch_meeting_notices"
    And I run all adhoc tasks
    And I log out
    And I log in as "boris"
    And I remember the plain text acceptance link in "Meeting time proposed" for "boris"
    And I move the meeting start at "expiry-meeting" into the past before reconciliation
    When I open My meetings in course "K"
    Then the meeting page should include the address "expiry-meeting"
    And I should see "Proposed time expired"
    When I visit the remembered meeting address "expiry-planner"
    Then the meeting address should match "expiry-meeting"
    And current time votes should be accepted by "Anna Finch" and pending for "Boris Finch"
    When I open the saved meeting notification link
    Then I should see "The meeting changed. Review its current status before taking action."
    And "Accept time" "button" should not exist
    And "Accept time" "link" should not exist
    And current time votes should be accepted by "Anna Finch" and pending for "Boris Finch"
    When I visit the remembered meeting address "expiry-meeting"
    And I confirm the meeting action "Request cancellation"
    Then I should see "Proposed time expired" in the "[data-meeting-current]" "css_element"
    And current cancellation votes should be accepted by "Boris Finch" and pending for "Anna Finch"
    When I click on "Propose another time" "link"
    And I fill the meeting interval 8 days from today at "14:00" for 30 minutes
    And I press "Propose another time"
    Then the meeting address should match "expiry-meeting"
    And the current meeting proposal should differ from "expired-time"
    And the current meeting interval should be 8 days from today at "14:00" for 30 minutes
    And current time votes should be accepted by "Boris Finch" and pending for "Anna Finch"
    And history proposal "expired-time" should show "Expired"
    And history proposal "expired-time" should show "Cancellation request replaced"
    And I should see "Awaiting confirmation of the new time" in the "[data-meeting-current]" "css_element"

  Scenario: B06 Beginning a confirmed meeting moves it to history before cron and releases the goal
    Given I log in as "teacher"
    And I open the SmoothLingua "speech" assignments page for "K"
    And I set the field "Select Speaking one" to "1"
    And I preview SmoothLingua "Replace groups" in "Pair" mode for "Pair"
    And I press "Apply changes"
    And I log out
    And I am on the "Agreement workshop" "smoothlingua activity" page logged in as "anna"
    And I open the meeting planner from player card "s1"
    And I remember the meeting address as "past-planner"
    And I fill the meeting interval 7 days from today at "12:00" for 45 minutes
    And I press "Propose a time"
    And I remember the meeting address as "past-meeting"
    And I remember the current meeting proposal as "past-time"
    And I confirm the meeting action "Request cancellation"
    And I log out
    And I log in as "boris"
    And I visit the remembered meeting address "past-meeting"
    And I confirm the meeting action "Accept time"
    And I open the Moodle calendar day 7 days from today
    And I remember the only SmoothLingua calendar event as "retained-event"
    And I move the meeting start at "past-meeting" into the past before reconciliation
    When I open My meetings in course "K"
    Then the meeting page should omit the address "past-meeting"
    When I click on "History" "link"
    Then the meeting page should include the address "past-meeting"
    When I open meeting row "past-meeting"
    Then I should see "Confirmed" in the "[data-meeting-current]" "css_element"
    And history proposal "past-time" should show "Cancellation request expired"
    And history "past-time" cancellation votes should be accepted by "Anna Finch" and pending for "Boris Finch"
    And the current meeting should offer no agreement commands
    When I open the Moodle calendar day -1 days from today
    Then the calendar day should show 1 SmoothLingua meeting events
    And the only SmoothLingua calendar event should match "retained-event"
    When I visit the remembered meeting address "past-planner"
    And I fill the meeting interval 8 days from today at "14:00" for 30 minutes
    And I press "Propose a time"
    And I remember the meeting address as "new-meeting"
    Then the meeting addresses "past-meeting" and "new-meeting" should have different "meetingid"
    When I open My meetings in course "K"
    Then the meeting page should include the address "new-meeting"
    And the meeting page should omit the address "past-meeting"
    When I click on "History" "link"
    And I open meeting row "past-meeting"
    Then the meeting address should match "past-meeting"
    And history proposal "past-time" should show "Cancellation request expired"

  Scenario: B07 Moodle rejects a missing session key and records replays and conflicts appropriately
    Given the following config values are set as admin:
      | enabled_stores | logstore_standard | tool_log |
    And I log in as "teacher"
    And I open the SmoothLingua "speech" assignments page for "K"
    And I set the field "Select Speaking one" to "1"
    And I preview SmoothLingua "Replace groups" in "Pair" mode for "Pair"
    And I press "Apply changes"
    And I log out
    And I am on the "Agreement workshop" "smoothlingua activity" page logged in as "anna"
    And I open the meeting planner from player card "s1"
    And I fill the meeting interval 7 days from today at "12:00" for 45 minutes
    And I retain the meeting form as "first-proposal-form"
    When I submit the retained meeting form "first-proposal-form" without its session key and Moodle rejects it
    And I open My meetings in course "K"
    Then I should see "No meetings are available in this section."
    When I submit the retained meeting form "first-proposal-form"
    And I remember the meeting address as "replay-meeting"
    And I remember the current meeting proposal as "original-proposal"
    And I click on "Propose another time" "link"
    And I fill the meeting interval 8 days from today at "14:00" for 30 minutes
    And I press "Propose another time"
    And I remember the current meeting proposal as "new-proposal"
    Then the current meeting proposal should differ from "original-proposal"
    When I submit the retained meeting form "first-proposal-form"
    Then I should see "This action was already recorded."
    And the meeting address should match "replay-meeting"
    And the current meeting proposal should match "new-proposal"
    And the current meeting interval should be 8 days from today at "14:00" for 30 minutes
    And the meeting history should contain 2 proposals
    When I submit the retained meeting form "first-proposal-form" with duration changed to 60 minutes
    Then I should see "This form was already submitted with different values."
    When I visit the remembered meeting address "replay-meeting"
    Then the current meeting proposal should match "new-proposal"
    And the meeting history should contain 2 proposals
    When I log out
    And I log in as "admin"
    And I open the Moodle site log for learner "anna"
    Then a Moodle meeting rejection log row should show "Session verification failed" without action URLs or invitation copy
    And a Moodle meeting rejection log row should show "The operation key was used for different input" without action URLs or invitation copy
