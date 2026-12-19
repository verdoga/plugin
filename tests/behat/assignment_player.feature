@mod @mod_smoothlingua @mod_smoothlingua_assignments
Feature: SmoothLingua learners work in their own assignment and pass
  In order to complete a lesson with my Moodle groups
  As a learner
  I need each group's work, materials and history to keep their own context

  Background:
    Given the following "courses" exist:
      | fullname          | shortname | enablecompletion |
      | Fieldwork course  | FIELD     | 1                |
    And the following "users" exist:
      | username | firstname | lastname |
      | teacher  | Taylor    | Finch    |
      | robin    | Robin     | Finch    |
      | wren     | Wren      | Finch    |
      | jay      | Jay       | Finch    |
      | lee      | Lee       | Finch    |
      | outsider | Kit       | Finch    |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | teacher  | FIELD  | editingteacher |
      | robin    | FIELD  | student        |
      | wren     | FIELD  | student        |
      | jay      | FIELD  | student        |
      | lee      | FIELD  | student        |
      | outsider | FIELD  | student        |
    And the following "groups" exist:
      | name   | course | idnumber |
      | Pair A | FIELD  | pair-a   |
      | Pair B | FIELD  | pair-b   |
      | Pair C | FIELD  | pair-c   |
      | Trio   | FIELD  | trio     |
    And the following "group members" exist:
      | group  | user  |
      | pair-a | robin |
      | pair-a | wren  |
      | pair-b | robin |
      | pair-b | jay   |
      | pair-c | robin |
      | pair-c | lee   |
      | trio   | robin |
      | trio   | wren  |
      | trio   | jay   |
    And the following SmoothLingua lesson "Fieldwork" is published in "FIELD":
      | id       | parent   | type      | title                    | answer |
      | routes   |          | variants  | Field routes             |        |
      | common   | routes   | text      | Common field instructions |      |
      | north    | routes   | variant   | North                    |        |
      | northdoc | north    | file      | Private north field notes |      |
      | northjob | north    | task      | North practice           |        |
      | northq   | northjob | question  | Enter the field colour   | red    |
      | northkey | northjob | answerKey | Answers                  |        |
      | northref | northkey | text      | North solution           |        |
      | south    | routes   | variant   | South                    |        |
      | southdoc | south    | file      | Private south field notes |      |
      | southjob | south    | task      | South practice           |        |
      | southq   | southjob | question  | Enter the field colour   | red    |
      | southkey | southjob | answerKey | Answers                  |        |
      | southref | southkey | text      | South solution           |        |
    And the SmoothLingua lesson "Fieldwork" has group mode "Visible groups"
    And the SmoothLingua lesson "Fieldwork" tracks completion of all work

  @javascript @sl_assignment_p1
  Scenario: Each assigned pair contributes independently to course completion
    Given I log in as "teacher"
    And I open the SmoothLingua "speech" assignments page for "FIELD"
    And I set the field "Select Field routes" to "1"
    And I preview SmoothLingua "Replace groups" in "Pair" mode for "Pair A,Pair B"
    And I press "Apply changes"
    And I log out
    When I am on the "Fieldwork" "smoothlingua activity" page logged in as "robin"
    Then the SmoothLingua composition "Pair A" should show "Wren Finch"
    And the SmoothLingua composition "Pair B" should show "Jay Finch"
    And I remember the SmoothLingua composition "Pair A" as "initial Pair A"
    And I remember the SmoothLingua composition "Pair B" as "initial Pair B"
    And the SmoothLingua composition "Pair A" should show pass "1" as "incomplete"
    And the SmoothLingua composition "Pair B" should show pass "1" as "incomplete"
    When I choose the SmoothLingua composition "Pair A"
    And I submit "red" in SmoothLingua branch work "1"
    And I reload the page
    Then the SmoothLingua composition "Pair A" should show pass "1" as "complete"
    And the SmoothLingua composition "Pair B" should show pass "1" as "incomplete"
    And the SmoothLingua statistics should report "0" of 1 completed pages
    When I choose the SmoothLingua composition "Pair B"
    And I submit "red" in SmoothLingua branch work "1"
    And I reload the page
    Then the SmoothLingua composition "Pair B" should show pass "1" as "complete"
    And the SmoothLingua statistics should report "1" of 1 completed pages
    And I run all adhoc tasks
    And I log out
    And I am on the "FIELD" course page logged in as "teacher"
    And I navigate to "Reports" in current page administration
    And I click on "Activity completion" "link"
    And the stock Moodle completion report should show "Fieldwork" for "Robin Finch" as "completed"
    And I log out
    When I am on the "Fieldwork" "smoothlingua activity" page logged in as "robin"
    And I choose the SmoothLingua composition "Pair B"
    And I use "Redo" in SmoothLingua branch work "1"
    And I submit "blue" in SmoothLingua branch work "1"
    And I reload the page
    Then the SmoothLingua composition "Pair B" should show pass "1" as "incomplete"
    And the SmoothLingua statistics should report "0" of 1 completed pages
    And I run all adhoc tasks
    And I log out
    And I am on the "FIELD" course page logged in as "teacher"
    And I navigate to "Reports" in current page administration
    And I click on "Activity completion" "link"
    And "Robin Finch, Fieldwork: Not completed" "icon" should exist in the "Robin Finch" "table_row"
    When I open the SmoothLingua "speech" assignments page for "FIELD"
    And I set the field "Select Field routes" to "1"
    And I preview SmoothLingua "Remove groups" in "Pair" mode for "Pair B"
    And I press "Apply changes"
    And I run all adhoc tasks
    And I am on the "FIELD" course page
    And I navigate to "Reports" in current page administration
    And I click on "Activity completion" "link"
    Then the stock Moodle completion report should show "Fieldwork" for "Robin Finch" as "completed"
    And I log out
    And I am on the "Fieldwork" "smoothlingua activity" page logged in as "robin"
    And I open my SmoothLingua work history
    And I remember the SmoothLingua work history link for "Pair A"
    And my remembered SmoothLingua work history should show "red"
    And I remember the SmoothLingua work history link for "Pair B"
    And my remembered SmoothLingua work history should show "blue"

  @javascript @sl_assignment_p2
  Scenario: Two compositions using the same branch isolate drafts, results and late reads
    Given the following SmoothLingua lesson "Fieldwork" is published in "FIELD":
      | id       | parent   | type      | title                    | answer |
      | routes   |          | variants  | Field routes             |        |
      | common   | routes   | text      | Common field instructions |      |
      | north    | routes   | variant   | North                    |        |
      | northdoc | north    | file      | Private north field notes |      |
      | northjob | north    | task      | North practice           |        |
      | northq   | northjob | question  | Enter the field colour   | red    |
      | northkey | northjob | answerKey | Answers                  |        |
      | northref | northkey | text      | North solution           |        |
      | northseq | north    | task     | North sequence          |        |
      | norths1  | northseq | step     | First stage             |        |
      | northq1  | norths1  | question | First stage colour      | red    |
      | norths2  | northseq | step     | Second stage            |        |
      | northq2  | norths2  | question | Second stage colour     | red    |
      | south    | routes   | variant   | South                    |        |
      | southdoc | south    | file      | Private south field notes |      |
      | southjob | south    | task      | South practice           |        |
      | southq   | southjob | question  | Enter the field colour   | red    |
      | southkey | southjob | answerKey | Answers                  |        |
      | southref | southkey | text      | South solution           |        |
      | southseq | south    | task     | South sequence          |        |
      | souths1  | southseq | step     | First stage             |        |
      | southq1  | souths1  | question | First stage colour      | red    |
      | souths2  | southseq | step     | Second stage            |        |
      | southq2  | souths2  | question | Second stage colour     | red    |
    And I log in as "teacher"
    And I open the SmoothLingua "speech" assignments page for "FIELD"
    And I set the field "Select Field routes" to "1"
    And I preview SmoothLingua "Replace groups" in "Pair" mode for "Pair A,Pair B,Pair C"
    And I press "Apply changes"
    And I log out
    And I am on the "Fieldwork" "smoothlingua activity" page logged in as "robin"
    And I remember two SmoothLingua compositions with the same branch
    When I choose remembered SmoothLingua composition "matching first"
    And I enter "red" in SmoothLingua branch work "1"
    And I advance the first stage in SmoothLingua branch work "2"
    And I choose remembered SmoothLingua composition "matching second"
    And SmoothLingua branch work "2" should show "First stage" as the current stage
    And I enter "blue" in SmoothLingua branch work "1"
    And I choose remembered SmoothLingua composition "matching first"
    Then SmoothLingua branch work "1" should be editable with value "red"
    And SmoothLingua branch work "2" should show "Second stage" as the current stage
    When I use "Done" in SmoothLingua branch work "1"
    And I open Answers in SmoothLingua branch work "1"
    Then SmoothLingua branch work "1" should be read-only with value "red"
    When I choose remembered SmoothLingua composition "matching second"
    Then SmoothLingua branch work "1" should be editable with value "blue"
    And "Redo" should be unavailable in SmoothLingua branch work "1"
    When I use "Done" in SmoothLingua branch work "1"
    Then SmoothLingua branch work "1" should be read-only with value "blue"
    When I use "Redo" in SmoothLingua branch work "1"
    And I enter "Unsubmitted revision" in SmoothLingua branch work "1"
    And I choose remembered SmoothLingua composition "matching first"
    Then SmoothLingua branch work "1" should be read-only with value "red"
    And I should see "Common field instructions"
    When I choose remembered SmoothLingua composition "matching second"
    Then SmoothLingua branch work "1" should be editable with value "Unsubmitted revision"
    When I reload the page
    Then SmoothLingua branch work "1" should be read-only with value "blue"
    And I should see "Common field instructions"
    When I deliver a late read for "matching first" after selecting "matching second" in SmoothLingua
    Then the late SmoothLingua read should preserve the newer panel and focus
    And SmoothLingua branch work "1" should be read-only with value "blue"
    When I choose remembered SmoothLingua composition "matching first"
    Then SmoothLingua branch work "2" should show "First stage" as the current stage

  @javascript @sl_assignment_p3
  Scenario: Personal and group submissions keep distinct work history
    Given I am on the "Fieldwork" "smoothlingua activity" page logged in as "robin"
    And I press "North"
    And I submit "red" in SmoothLingua branch work "1"
    And I log out
    And I log in as "teacher"
    And I open the SmoothLingua "speech" assignments page for "FIELD"
    And I set the field "Select Field routes" to "1"
    And I preview SmoothLingua "Replace groups" in "Pair" mode for "Pair A"
    And I press "Apply changes"
    And I log out
    When I am on the "Fieldwork" "smoothlingua activity" page logged in as "robin"
    Then the SmoothLingua composition "Pair A" should show pass "1" as "incomplete"
    When I choose the SmoothLingua composition "Pair A"
    And I submit "blue" in SmoothLingua branch work "1"
    And I log out
    And I log in as "teacher"
    And I open the SmoothLingua "speech" assignments page for "FIELD"
    And I set the field "Select Field routes" to "1"
    And I preview SmoothLingua "Set individual mode" in "Individual" mode for ""
    And I press "Apply changes"
    And I log out
    And I am on the "Fieldwork" "smoothlingua activity" page logged in as "robin"
    And I press "North"
    Then SmoothLingua branch work "1" should be read-only with value "red"
    When I open my SmoothLingua work history
    Then I remember the SmoothLingua personal work history link for "northjob"
    And my remembered SmoothLingua work history should show "red"
    And I should see "Pair A"
    And I remember the SmoothLingua work history link for "Pair A"
    And my remembered SmoothLingua work history should show "blue"
    And I log out
    And I am on the "Fieldwork" "smoothlingua activity" page logged in as "outsider"
    Then my remembered SmoothLingua work history should be denied like a missing work

  @javascript @sl_assignment_p4
  Scenario: Nested speaking inherits the block composition and exposes only the assigned branch
    Given the following SmoothLingua lesson "Speech routes" is published in "FIELD":
      | id        | parent  | type     | title                |
      | speakers  |         | variants | Speaking routes      |
      | commonsay | speakers | text    | Open instructions    |
      | east      | speakers | variant | East                 |
      | easttalk  | east     | speaking | East discussion     |
      | west      | speakers | variant | West                 |
      | westtalk  | west     | speaking | West discussion     |
      | coast     | speakers | variant | Coast                |
      | coasttalk | coast    | speaking | Coast discussion    |
      | personal  |          | speaking | Standalone speaking |
    And the SmoothLingua lesson "Speech routes" has group mode "Visible groups"
    And I log in as "teacher"
    And I open the SmoothLingua "speech" assignments page for "FIELD"
    And I set the field "Select Speaking routes" to "1"
    And I set the field "Swap roles" to "1"
    And I preview SmoothLingua "Replace groups" in "Group" mode for "Trio"
    And I press "Apply changes"
    And I open the SmoothLingua "speech" assignments page for "FIELD"
    And I set the field "Select Standalone speaking" to "1"
    And I preview SmoothLingua "Replace groups" in "Pair" mode for "Pair A"
    And I press "Apply changes"
    And I log out
    When I am on the "Speech routes" "smoothlingua activity" page logged in as "robin"
    And I choose the SmoothLingua composition "Trio"
    Then I should see "Open instructions"
    And the SmoothLingua speaking branch for "Trio" should list "Wren Finch" and "Jay Finch" as the only discussion partners
    And the SmoothLingua composition "Pair A" should show "Wren Finch"
    And the SmoothLingua composition "Trio" should show pass "1" as "incomplete"
    And "Swap roles" "button" should not exist
    And "Done" "button" should not exist
    And the SmoothLingua speaking link in the assigned branch for "Trio" should open its chat in "Speech routes"
    And "Open meeting" "link" should not exist
    And I log out
    And I am on the "Speech routes" "smoothlingua activity" page logged in as "wren"
    And I choose the SmoothLingua composition "Trio"
    And the SmoothLingua speaking branch for "Trio" should list "Robin Finch" and "Jay Finch" as the only discussion partners
    And I log out
    And I am on the "Speech routes" "smoothlingua activity" page logged in as "jay"
    And I choose the SmoothLingua composition "Trio"
    And the SmoothLingua speaking branch for "Trio" should list "Robin Finch" and "Wren Finch" as the only discussion partners
    And I log out
    When I am on the "Speech routes" "smoothlingua activity" page logged in as "outsider"
    Then I should see "Open instructions"
    And I should not see "East discussion"
    And I should not see "West discussion"
    And I should not see "Coast discussion"
    And "Swap roles" "button" should not exist
    And "a[href*='/mod/smoothlingua/speaking.php?']" "css_element" should not exist in the "[role='main']" "css_element"

  @javascript @sl_assignment_p5
  Scenario Outline: A stale submission is denied before background reconciliation
    Given the following "roles" exist:
      | shortname | name           | archetype |
      | partner   | Course partner | student   |
    And the following "role assigns" exist:
      | user | role    | contextlevel | reference |
      | wren | partner | Course       | FIELD     |
    And I log in as "teacher"
    And I open the SmoothLingua "speech" assignments page for "FIELD"
    And I set the field "Select Field routes" to "1"
    And I preview SmoothLingua "Replace groups" in "Pair" mode for "Pair A,Pair B"
    And I press "Apply changes"
    And I log out
    And I am on the "Fieldwork" "smoothlingua activity" page logged in as "robin"
    And I choose the SmoothLingua composition "Pair A"
    And I submit "red" in SmoothLingua branch work "1"
    And I reload the page
    And I use "Redo" in SmoothLingua branch work "1"
    And I enter "Stale answer" in SmoothLingua branch work "1"
    When "<change>" changes the Moodle composition "Pair A" for "Fieldwork" in "FIELD"
    And I use "Done" in SmoothLingua branch work "1"
    Then the stale SmoothLingua work should offer to reload the lesson
    When I open my SmoothLingua work history
    Then I should see "Pair A"
    And I remember the SmoothLingua work history link for "Pair A"
    And my remembered SmoothLingua work history should show "red"
    And my remembered SmoothLingua work history should show "Pass 1"
    And I log out
    And I log in as "teacher"
    And I open the SmoothLingua "speech" assignments page for "FIELD"
    And I should see "Needs reassignment" in the "Field routes" "table_row"
    And I should see "Pair B" in the "Field routes" "table_row"
    And Moodle replaces "wren" with "lee" in group "Pair A" in course "FIELD"
    And I reload the page
    And I set the field "Select Field routes" to "1"
    And I preview SmoothLingua "Replace groups" in "Pair" mode for "Pair A,Pair B"
    And I press "Apply changes"
    And I log out
    When I am on the "Fieldwork" "smoothlingua activity" page logged in as "robin"
    And I choose the SmoothLingua composition "Pair A"
    Then the SmoothLingua composition "Pair A" should show "Lee Finch"
    And the SmoothLingua composition "Pair A" should show pass "1" as "incomplete"
    And SmoothLingua branch work "1" should be editable with value ""
    And the SmoothLingua composition "Pair B" should show "Jay Finch"

    Examples:
      | change     |
      | Membership |
      | Permission |

  @javascript @sl_assignment_p6
  Scenario: Teacher previews have no submissions and temporarily hidden lessons keep the learner's pass
    Given I log in as "teacher"
    And I open the SmoothLingua "speech" assignments page for "FIELD"
    And I set the field "Select Field routes" to "1"
    And I preview SmoothLingua "Replace groups" in "Pair" mode for "Pair A"
    And I press "Apply changes"
    And I am on the "Fieldwork" "smoothlingua activity" page
    When I press "North"
    Then SmoothLingua branch work "1" should be ready to submit as "northjob"
    When I submit "red" in SmoothLingua branch work "1"
    And I open Answers in SmoothLingua branch work "1"
    And I use "Redo" in SmoothLingua branch work "1"
    And I press "South"
    Then SmoothLingua branch work "1" should be ready to submit as "southjob"
    When I open SmoothLingua work "southjob"
    And I enter "red" in input "1" of SmoothLingua node "southq"
    And I activate "Done" in SmoothLingua work "southjob"
    Then SmoothLingua input "1" of "southq" should be read-only with value "red"
    When I reload the page
    And I press "South"
    Then SmoothLingua branch work "1" should be ready to submit as "southjob"
    And SmoothLingua branch work "1" should be editable with value ""
    And "//dl[@data-sl-statistics][count(dt)=1 and count(dd)=1][dt[normalize-space(.)='Lesson progress']][dd[normalize-space(.)='Statistics unavailable']][not(.//time)]" "xpath_element" should exist
    And "Swap roles" "button" should not exist
    And "a[href*='workhistory.php']" "css_element" should not exist
    And I log out
    And I am on the "Fieldwork" "smoothlingua activity" page logged in as "robin"
    And I choose the SmoothLingua composition "Pair A"
    And I remember the SmoothLingua composition "Pair A" as "before hiding"
    And I bookmark the current SmoothLingua branch resources
    When Moodle hides the SmoothLingua lesson "Fieldwork"
    Then the bookmarked SmoothLingua lesson and branch resources should be denied
    When Moodle shows the SmoothLingua lesson "Fieldwork"
    And I reload the page
    Then the SmoothLingua composition "Pair A" should match "before hiding"
    And I should see "Common field instructions"
    And the bookmarked SmoothLingua branch resources should be available

  @javascript @sl_score_a11 @sl_score_r2
  Scenario: A teacher preview shows its own score while the same user's accepted learner work survives
    Given the following "users" exist:
      | username | firstname | lastname |
      | reviewer | Riley     | Finch    |
    And the following "course enrolments" exist:
      | user     | course | role    |
      | reviewer | FIELD  | teacher |
    And the following SmoothLingua lesson "Role preview" is published in "FIELD":
      | id               | parent        | type      | title               | answer |
      | preview-owner    |               | task      | Role practice       |        |
      | preview-left     | preview-owner | question  | First checked item  | cedar  |
      | preview-right    | preview-owner | question  | Second checked item | birch  |
      | preview-note     | preview-owner | question  | Field notes         |        |
      | preview-key      | preview-owner | answerKey | Answers             |        |
      | preview-key-text | preview-key   | text      | Role practice key   |        |
    And I log in as "teacher"
    And I open SmoothLingua review settings for "FIELD"
    And I save SmoothLingua review settings with peer "0" and teacher "1"
    And I am on the "Fieldwork course" course page
    When I follow "Switch role to..." in the user menu
    And I press "Student"
    And I follow "Role preview"
    And I open SmoothLingua work "preview-owner"
    And I enter "cedar" in input "1" of SmoothLingua node "preview-left"
    And I enter "birch" in input "1" of SmoothLingua node "preview-right"
    And I enter "My accepted field notes" in input "1" of SmoothLingua node "preview-note"
    And I activate "Done" in SmoothLingua work "preview-owner"
    And I run all adhoc tasks
    And I reload the page
    And I open SmoothLingua work "preview-owner"
    Then SmoothLingua work "preview-owner" should show the score "2 of 2 correct (100.00%)"
    And SmoothLingua work "preview-owner" should be completed
    And the SmoothLingua text feedback should match:
      | node          | input | value | mark    |
      | preview-left  | 1     | cedar | Correct |
      | preview-right | 1     | birch | Correct |
    And SmoothLingua input "1" of "preview-note" should be read-only with value "My accepted field notes"
    And I should see "Teacher review pending" in the "[data-sl-node-source='preview-owner']" "css_element"
    And SmoothLingua has "1" submitted attempts for "teacher" in activity "Role preview"
    When I follow "Return to my normal role" in the user menu
    And I am on the "Role preview" "smoothlingua activity" page
    And I open SmoothLingua work "preview-owner"
    Then SmoothLingua work "preview-owner" should have no score
    And SmoothLingua input "1" of "preview-left" should be editable with value ""
    And SmoothLingua input "1" of "preview-right" should be editable with value ""
    And SmoothLingua input "1" of "preview-note" should be editable with value ""
    And SmoothLingua node "preview-left" should have no feedback marks
    And SmoothLingua node "preview-right" should have no feedback marks
    And SmoothLingua node "preview-key" should be hidden
    And I should not see "Teacher review pending" in the "[data-sl-node-source='preview-owner']" "css_element"
    And "a[href*='/mod/smoothlingua/export.php']" "css_element" should not exist
    When I enter "granite" in input "1" of SmoothLingua node "preview-left"
    And I enter "quartz" in input "1" of SmoothLingua node "preview-right"
    And I activate "Done" in SmoothLingua work "preview-owner"
    Then SmoothLingua work "preview-owner" should show the score "0 of 2 correct (0.00%)"
    And the SmoothLingua text feedback should match:
      | node          | input | value   | mark      |
      | preview-left  | 1     | granite | Incorrect |
      | preview-right | 1     | quartz  | Incorrect |
    And SmoothLingua input "1" of "preview-note" should be read-only with value ""
    And I should not see "Teacher review pending" in the "[data-sl-node-source='preview-owner']" "css_element"
    And "a[href*='/mod/smoothlingua/export.php']" "css_element" should not exist
    And I open the SmoothLingua Answers "preview-key"
    And I should see "Role practice key" in the "[data-sl-node-source='preview-key']" "css_element"
    When I activate "Redo" in SmoothLingua work "preview-owner"
    Then "Done" should be available in SmoothLingua work "preview-owner"
    And SmoothLingua work "preview-owner" should have no score
    And SmoothLingua input "1" of "preview-left" should be editable with value ""
    And SmoothLingua input "1" of "preview-right" should be editable with value ""
    And SmoothLingua node "preview-left" should have no feedback marks
    And SmoothLingua node "preview-right" should have no feedback marks
    And SmoothLingua node "preview-key" should be hidden
    When I enter "slate" in input "1" of SmoothLingua node "preview-left"
    And I enter "basalt" in input "1" of SmoothLingua node "preview-right"
    And I activate "Done" in SmoothLingua work "preview-owner"
    Then SmoothLingua work "preview-owner" should show the score "0 of 2 correct (0.00%)"
    When I reload the page
    And I open SmoothLingua work "preview-owner"
    Then SmoothLingua work "preview-owner" should have no score
    And SmoothLingua input "1" of "preview-left" should be editable with value ""
    And SmoothLingua input "1" of "preview-right" should be editable with value ""
    And SmoothLingua node "preview-left" should have no feedback marks
    And SmoothLingua node "preview-right" should have no feedback marks
    And SmoothLingua node "preview-key" should be hidden
    And SmoothLingua has "1" submitted attempts for "teacher" in activity "Role preview"
    And SmoothLingua activity "Role preview" should have these saved scores for "teacher":
      | correct | total |
      | 2       | 2     |
    When I follow "Switch role to..." in the user menu
    And I press "Student"
    And I am on the "Role preview" "smoothlingua activity" page
    And I open SmoothLingua work "preview-owner"
    Then SmoothLingua work "preview-owner" should show the score "2 of 2 correct (100.00%)"
    And the SmoothLingua text feedback should match:
      | node          | input | value | mark    |
      | preview-left  | 1     | cedar | Correct |
      | preview-right | 1     | birch | Correct |
    And SmoothLingua input "1" of "preview-note" should be read-only with value "My accepted field notes"
    And I should see "Teacher review pending" in the "[data-sl-node-source='preview-owner']" "css_element"
    When I click on "section[aria-labelledby$='-history'] a[href*='workhistory.php']" "css_element"
    Then the SmoothLingua page shows a score of "100" percent
    And I should see "My accepted field notes"
    And I should see "cedar"
    And I should see "birch"
    And SmoothLingua review stage "Teacher review" shows "Pending"

  @javascript @sl_a01
  Scenario Outline: Group-assigned practice limits marks and praise to the current participant and assignment
    Given the following SmoothLingua lesson "Assigned trails" is published in "FIELD":
      | id          | parent    | type     | title            | answer | include |
      | live-routes |           | variants | Live routes      |        |         |
      | live-north  | live-routes | variant | Live North      |        |         |
      | live-n-job  | live-north | task    | North trail      |        |         |
      | live-n-q    | live-n-job | question | Field colour    | red    |         |
      | live-south  | live-routes | variant | Live South      |        |         |
      | live-s-job  | live-south | task    | South trail      |        |         |
      | live-s-q    | live-s-job | question | Field colour    | red    |         |
      | live-west   | live-routes | variant | Live West       |        | <west>    |
      | live-w-job  | live-west | task     | West trail       |        | <west>    |
      | live-w-q    | live-w-job | question | Field colour     | red    | <west>    |
    And the SmoothLingua lesson "Assigned trails" has group mode "Visible groups"
    And I log in as "teacher"
    And I open the SmoothLingua "speech" assignments page for "FIELD"
    And I set the field "Select Live routes" to "1"
    And I set the field "Swap roles" to "1"
    And I preview SmoothLingua "Replace groups" in "<mode>" mode for "<group>"
    And I press "Apply changes"
    And I log out
    When I am on the "Assigned trails" "smoothlingua activity" page logged in as "robin"
    And I choose the SmoothLingua composition "<group>"
    And I remember the SmoothLingua composition "<group>" as "initial trail"
    Then the SmoothLingua composition "<group>" should show pass "1" as "incomplete"
    And the SmoothLingua statistics should report "0" of 1 completed pages
    And "[data-sl-work-perfect]" "css_element" should not exist
    When the learners "<participants>" submit and rotate SmoothLingua pass 1 in "Assigned trails" for "<group>"
    Then SmoothLingua should open pass "2" for "<last>" with branch order "<order>"
    When I log out
    And I am on the "Assigned trails" "smoothlingua activity" page logged in as "robin"
    And I choose the SmoothLingua composition "<group>"
    Then the SmoothLingua composition "<group>" should show pass "2" as "incomplete"
    And the SmoothLingua composition "<group>" should have the next role after "initial trail" in "<order>"
    And SmoothLingua branch work "1" should be editable with value ""
    And "[data-sl-work-perfect]" "css_element" should not exist
    When I submit "red" in SmoothLingua branch work "1"
    Then "[data-sl-work-perfect]" "css_element" should be visible
    When I log out
    And I am on the "Assigned trails" "smoothlingua activity" page logged in as "wren"
    And I choose the SmoothLingua composition "<group>"
    Then SmoothLingua branch work "1" should be editable with value ""
    And "[data-sl-work-perfect]" "css_element" should not exist
    When I log out
    And I am on the "Assigned trails" "smoothlingua activity" page logged in as "outsider"
    Then "[data-sl-work-perfect]" "css_element" should not exist
    And the authenticated SmoothLingua document and player data should omit:
      | North trail |
      | South trail |
      | West trail  |

    Examples:
      | mode  | group  | participants   | last | order                          | west |
      | Pair  | Pair A | robin,wren     | wren | Live North,Live South           | no   |
      | Group | Trio   | robin,wren,jay | jay  | Live North,Live South,Live West | yes  |

  @javascript @sl_a02
  Scenario Outline: Each participant supplies separate speaking evidence in the joint Moodle chat
    Given the following SmoothLingua lesson "Paired journal" is published in "FIELD":
      | id       | parent | type     | title         |
      | pairtalk |        | speaking | Pair journal  |
    And the SmoothLingua lesson "Paired journal" has group mode "Visible groups"
    And I log in as "teacher"
    And I open the SmoothLingua "speech" assignments page for "FIELD"
    And I set the field "Select Pair journal" to "1"
    And I preview SmoothLingua "Replace groups" in "Pair" mode for "Pair A"
    And I press "Apply changes"
    And I log out
    When I am on the "Paired journal" "smoothlingua activity" page logged in as "robin"
    And I open the player speaking chat for "pairtalk"
    Then speaking "Done" should be unavailable
    When I submit SmoothLingua speaking evidence "<kind>" named "Robin first proof"
    And I press speaking "Done"
    And I remember the speaking address as "paired journal"
    And I return to the speaking player tab
    And I reload the page
    Then the SmoothLingua statistics should report "1" of 1 completed pages
    And I remember the first accepted SmoothLingua speaking dates
    And "[data-sl-work-perfect]" "css_element" should not exist
    When I log out
    And I am on the "Paired journal" "smoothlingua activity" page logged in as "wren"
    And I open the player speaking chat for "pairtalk"
    Then speaking "Done" should be unavailable
    When I submit SmoothLingua speaking evidence "<kind>" named "Wren independent proof"
    And I press speaking "Done"
    And I return to the speaking player tab
    And I reload the page
    Then the SmoothLingua statistics should report "1" of 1 completed pages
    And "[data-sl-work-perfect]" "css_element" should not exist
    When I log out
    And I am on the "Paired journal" "smoothlingua activity" page logged in as "robin"
    And I open the player speaking chat for "pairtalk"
    And I press speaking "Redo"
    Then speaking "Send" should be available
    And speaking "Done" should be unavailable
    When I submit SmoothLingua speaking evidence "<kind>" named "Robin new proof"
    And the next SmoothLingua speaking submission can receive a distinct date
    And I press speaking "Done"
    And I return to the speaking player tab
    And I reload the page
    Then the SmoothLingua speaking dates should keep the original start and completion with a new latest submission
    And "[data-sl-work-perfect]" "css_element" should not exist
    When I log out
    And I log in as "outsider"
    Then the speaking address "paired journal" should deny access without revealing "Robin new proof"

    Examples:
      | kind |
      | text |
    @sl_requires_microphone
    Examples:
      | kind  |
      | voice |
