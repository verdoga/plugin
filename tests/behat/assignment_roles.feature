@mod @mod_smoothlingua @mod_smoothlingua_assignments
Feature: SmoothLingua exchanges roles after each participant completes their pass
  In order to practise each assigned role
  As a learner
  I need the same sequence of passes for my entire composition

  Background:
    Given the following "courses" exist:
      | fullname     | shortname | enablecompletion |
      | Survey camp  | CAMP      | 1                |
    And the following "users" exist:
      | username | firstname | lastname |
      | teacher  | Taylor    | Finch    |
      | robin    | Robin     | Finch    |
      | wren     | Wren      | Finch    |
      | jay      | Jay       | Finch    |
    And the following "course enrolments" exist:
      | user    | course | role           |
      | teacher | CAMP   | editingteacher |
      | robin   | CAMP   | student        |
      | wren    | CAMP   | student        |
      | jay     | CAMP   | student        |
    And the following "groups" exist:
      | name   | course | idnumber |
      | Pair A | CAMP   | pair-a   |
      | Pair B | CAMP   | pair-b   |
      | Trio   | CAMP   | trio     |
    And the following "group members" exist:
      | group  | user  |
      | pair-a | robin |
      | pair-a | wren  |
      | pair-b | robin |
      | pair-b | jay   |
      | trio   | robin |
      | trio   | wren  |
      | trio   | jay   |
    And the following SmoothLingua lesson "Survey" is published in "CAMP":
      | id        | parent   | type     | title                | answer |
      | routes    |          | variants | Survey routes        |        |
      | shared    | routes   | text     | Shared instructions  |        |
      | north     | routes   | variant  | North                |        |
      | northdoc  | north    | file     | North survey notes   |        |
      | northjob  | north    | task     | North practice       |        |
      | northq    | northjob | question | What colour is used? | red    |
      | south     | routes   | variant  | South                |        |
      | southdoc  | south    | file     | South survey notes   |        |
      | southjob  | south    | task     | South practice       |        |
      | southq    | southjob | question | What colour is used? | red    |
    And the SmoothLingua lesson "Survey" has group mode "Visible groups"
    And the SmoothLingua lesson "Survey" tracks completion of all work

  @javascript @sl_assignment_r1a
  Scenario: Automatic material acknowledgement records only the installed assignment
    Given the following SmoothLingua lesson "Survey materials" is published in "CAMP":
      | id       | parent   | type     | title                |
      | routes   |          | variants | Material routes      |
      | shared   | routes   | text     | Shared instructions  |
      | north    | routes   | variant  | North                |
      | northdoc | north    | file     | North material notes |
      | south    | routes   | variant  | South                |
      | southdoc | south    | file     | South material notes |
    And the SmoothLingua lesson "Survey materials" has group mode "Visible groups"
    And I log in as "teacher"
    And I open the SmoothLingua "speech" assignments page for "CAMP"
    And I set the field "Select Material routes" to "1"
    And I set the field "Swap roles" to "1"
    And I preview SmoothLingua "Replace groups" in "Pair" mode for "Pair A,Pair B"
    And I press "Apply changes"
    And I log out
    When I am on the "Survey materials" "smoothlingua activity" page logged in as "robin"
    Then the SmoothLingua composition "Pair A" should show pass "1" as "incomplete"
    And the SmoothLingua composition "Pair B" should show pass "1" as "incomplete"
    And I observe the next SmoothLingua material acknowledgement
    When I choose the SmoothLingua composition "Pair A"
    Then the displayed SmoothLingua material for "Pair A" should be acknowledged through POST
    When I reload the page
    Then the SmoothLingua composition "Pair A" should show pass "1" as "complete"
    And the SmoothLingua composition "Pair B" should show pass "1" as "incomplete"
    And the SmoothLingua composition "Pair A" should show "Waiting for everyone to complete this pass"
    And SmoothLingua swap for "Pair A" should be unavailable

  @sl_assignment_r1b
  Scenario: Opening a material and its file leaves the pass pending until the native view form is submitted
    Given the following SmoothLingua lesson "Survey materials" is published in "CAMP":
      | id       | parent   | type     | title                |
      | routes   |          | variants | Material routes      |
      | shared   | routes   | text     | Shared instructions  |
      | north    | routes   | variant  | North                |
      | northdoc | north    | file     | North material notes |
      | south    | routes   | variant  | South                |
      | southdoc | south    | file     | South material notes |
    And the SmoothLingua lesson "Survey materials" has group mode "Visible groups"
    And I log in as "teacher"
    And I open the SmoothLingua "speech" assignments page for "CAMP"
    And I set the field "Select Material routes" to "1"
    And I set the field "Swap roles" to "1"
    And I preview SmoothLingua "Replace groups" in "Pair" mode for "Pair A"
    And I press "Apply changes"
    And I log out
    When I am on the "Survey materials" "smoothlingua activity" page logged in as "robin"
    And I choose the SmoothLingua composition "Pair A"
    And I bookmark the current SmoothLingua branch resources
    And the bookmarked SmoothLingua branch resources should be available
    Then the SmoothLingua composition "Pair A" should show pass "1" as "incomplete"
    And SmoothLingua swap for "Pair A" should be unavailable
    When I press "Confirm material viewed"
    Then the SmoothLingua composition "Pair A" should show pass "1" as "complete"
    And SmoothLingua swap for "Pair A" should be unavailable
    And I log out
    When I am on the "Survey materials" "smoothlingua activity" page logged in as "wren"
    And I choose the SmoothLingua composition "Pair A"
    And I press "Confirm material viewed"
    Then SmoothLingua swap for "Pair A" should be available
    When I confirm SmoothLingua swap for "Pair A" with "pointer"
    Then the SmoothLingua composition "Pair A" should show "Confirmation accepted. Waiting for the other participants."
    And I log out
    When I am on the "Survey materials" "smoothlingua activity" page logged in as "robin"
    And I confirm SmoothLingua swap for "Pair A" with "pointer"
    Then the SmoothLingua composition "Pair A" should show pass "2" as "incomplete"

  @javascript @sl_assignment_r2
  Scenario: A one-pass composition requires both tasks and enabling swaps starts a fresh cycle
    Given the following SmoothLingua lesson "Survey" is published in "CAMP":
      | id        | parent   | type     | title                | answer |
      | routes    |          | variants | Survey routes        |        |
      | north     | routes   | variant  | North                |        |
      | northjob  | north    | task     | North practice one   |        |
      | northq    | northjob | question | What colour is used? | red    |
      | northjob2 | north    | task     | North practice two   |        |
      | northq2   | northjob2| question | What colour is used? | red    |
      | south     | routes   | variant  | South                |        |
      | southjob  | south    | task     | South practice one   |        |
      | southq    | southjob | question | What colour is used? | red    |
      | southjob2 | south    | task     | South practice two   |        |
      | southq2   | southjob2| question | What colour is used? | red    |
    And I log in as "teacher"
    And I open the SmoothLingua "speech" assignments page for "CAMP"
    And I set the field "Select Survey routes" to "1"
    And I preview SmoothLingua "Replace groups" in "Pair" mode for "Pair A"
    And I press "Apply changes"
    And I log out
    When I am on the "Survey" "smoothlingua activity" page logged in as "robin"
    And I choose the SmoothLingua composition "Pair A"
    And I submit "red" in SmoothLingua branch work "1"
    And I reload the page
    Then the SmoothLingua composition "Pair A" should show pass "1" as "incomplete"
    When I submit "red" in SmoothLingua branch work "2"
    And I reload the page
    Then the SmoothLingua composition "Pair A" should show pass "1" as "complete"
    And SmoothLingua page "Field" should be completed in both page navigations
    And SmoothLingua swap for "Pair A" should be unavailable
    And I remember the SmoothLingua composition "Pair A" as "one pass"
    And I log out
    When I am on the "Survey" "smoothlingua activity" page logged in as "wren"
    And I choose the SmoothLingua composition "Pair A"
    Then the SmoothLingua composition "Pair A" should show pass "1" as "incomplete"
    When I submit "red" in SmoothLingua branch work "1"
    And I submit "red" in SmoothLingua branch work "2"
    And I reload the page
    Then the SmoothLingua composition "Pair A" should show "Pass 1 of 1"
    And the SmoothLingua composition "Pair A" should show pass "1" as "complete"
    And SmoothLingua swap for "Pair A" should be unavailable
    And I log out
    When I log in as "teacher"
    And I open the SmoothLingua "speech" assignments page for "CAMP"
    And I set the field "Select Survey routes" to "1"
    And I set the field "Swap roles" to "1"
    And I preview SmoothLingua "Replace groups" in "Pair" mode for "Pair A"
    And I press "Apply changes"
    And I log out
    And I am on the "Survey" "smoothlingua activity" page logged in as "robin"
    And I choose the SmoothLingua composition "Pair A"
    Then the SmoothLingua composition "Pair A" should be a different assignment from "one pass"
    And the SmoothLingua composition "Pair A" should show "Pass 1 of 2"
    And the SmoothLingua composition "Pair A" should show pass "1" as "incomplete"
    And I open my SmoothLingua work history
    And I remember the SmoothLingua work history link for "Pair A"
    And my remembered SmoothLingua work history should show "red"

  @javascript @sl_assignment_r3
  Scenario: A three-person composition advances twice through every authored branch
    Given the following SmoothLingua lesson "Trio survey" is published in "CAMP":
      | id       | parent  | type     | title           | answer |
      | routes   |         | variants | Three routes    |        |
      | north    | routes  | variant  | North           |        |
      | northjob | north   | task     | North practice  |        |
      | northq   | northjob| question | Enter colour    | red    |
      | south    | routes  | variant  | South           |        |
      | southjob | south   | task     | South practice  |        |
      | southq   | southjob| question | Enter colour    | red    |
      | west     | routes  | variant  | West            |        |
      | westjob  | west    | task     | West practice   |        |
      | westq    | westjob | question | Enter colour    | red    |
    And the SmoothLingua lesson "Trio survey" has group mode "Visible groups"
    And I log in as "teacher"
    And I open the SmoothLingua "speech" assignments page for "CAMP"
    And I set the field "Select Three routes" to "1"
    And I set the field "Swap roles" to "1"
    And I preview SmoothLingua "Replace groups" in "Group" mode for "Trio"
    And I press "Apply changes"
    And I log out
    When the following learners complete SmoothLingua pass "1" in "Trio survey" for "Trio":
      | learner | answer |
      | robin   | red    |
      | wren    | red    |
      | jay     | red    |
    Then the initial SmoothLingua roles should be distinct across "robin,wren,jay"
    When the following learners confirm SmoothLingua pass "1" in "Trio survey" for "Trio":
      | learner |
      | robin   |
      | wren    |
      | jay     |
    Then SmoothLingua should open pass "2" for "jay" with branch order "North,South,West"
    When the following learners complete SmoothLingua pass "2" in "Trio survey" for "Trio":
      | learner | answer |
      | robin   | red    |
      | wren    | red    |
      | jay     | red    |
    And the following learners confirm SmoothLingua pass "2" in "Trio survey" for "Trio":
      | learner |
      | robin   |
      | wren    |
      | jay     |
    Then SmoothLingua should open pass "3" for "jay" with branch order "North,South,West"
    When the following learners complete SmoothLingua pass "3" in "Trio survey" for "Trio":
      | learner | answer |
      | robin   | red    |
      | wren    | red    |
      | jay     | red    |
    Then the SmoothLingua composition "Trio" should show "Pass 3 of 3"
    And the SmoothLingua composition "Trio" should show "All roles completed"
    And SmoothLingua swap for "Trio" should be unavailable
    And SmoothLingua page "Field" should be completed in both page navigations
    And each SmoothLingua learner should have followed the authored branch order "North,South,West"

  @javascript @sl_assignment_r4
  Scenario: Only an insufficient final submission invalidates accepted swap confirmations
    Given the following SmoothLingua lesson "Survey" is published in "CAMP":
      | id        | parent   | type     | title                | answer |
      | routes    |          | variants | Survey routes        |        |
      | shared    | routes   | text     | Shared instructions  |        |
      | north     | routes   | variant  | North                |        |
      | northdoc  | north    | file     | North survey notes   |        |
      | northjob  | north    | task     | North practice       |        |
      | northq    | northjob | question | What colour is used? | red    |
      | northseq | north    | task     | North sequence          |        |
      | norths1  | northseq | step     | First stage             |        |
      | northq1  | norths1  | question | First stage colour      | red    |
      | norths2  | northseq | step     | Second stage            |        |
      | northq2  | norths2  | question | Second stage colour     | red    |
      | south     | routes   | variant  | South                |        |
      | southdoc  | south    | file     | South survey notes   |        |
      | southjob  | south    | task     | South practice       |        |
      | southq    | southjob | question | What colour is used? | red    |
      | southseq | south    | task     | South sequence          |        |
      | souths1  | southseq | step     | First stage             |        |
      | southq1  | souths1  | question | First stage colour      | red    |
      | souths2  | southseq | step     | Second stage            |        |
      | southq2  | souths2  | question | Second stage colour     | red    |
    And I log in as "teacher"
    And I open the SmoothLingua "speech" assignments page for "CAMP"
    And I set the field "Select Survey routes" to "1"
    And I set the field "Swap roles" to "1"
    And I preview SmoothLingua "Replace groups" in "Pair" mode for "Pair A"
    And I press "Apply changes"
    And I log out
    And I am on the "Survey" "smoothlingua activity" page logged in as "robin"
    And I choose the SmoothLingua composition "Pair A"
    And I submit "red" in SmoothLingua branch work "1"
    And I complete both stages in SmoothLingua branch work "2"
    And I open the same SmoothLingua activity in a separate Moodle session for "wren"
    And I choose the SmoothLingua composition "Pair A"
    And I submit "red" in SmoothLingua branch work "1"
    And I complete both stages in SmoothLingua branch work "2"
    And I reload the page
    And I remember the SmoothLingua swap form for "Pair A" as "before reset"
    And I return to the "first" SmoothLingua learner session
    And I reload the page
    And I confirm SmoothLingua swap for "Pair A" with "pointer"
    And I use "Redo" in SmoothLingua branch work "1"
    And I enter "blue" in SmoothLingua branch work "1"
    And I use "Redo exercise" in SmoothLingua branch work "2"
    And I advance the first stage in SmoothLingua branch work "2"
    When I return to the "second" SmoothLingua learner session
    And I reload the page
    Then SmoothLingua swap for "Pair A" should be available
    And the SmoothLingua swap form for "Pair A" should keep the version from "before reset"
    When I return to the "first" SmoothLingua learner session
    And I use "Done" in SmoothLingua branch work "1"
    And I reload the page
    Then the SmoothLingua composition "Pair A" should show pass "1" as "incomplete"
    And SmoothLingua swap for "Pair A" should be unavailable
    When I use "Redo" in SmoothLingua branch work "1"
    And I submit "red" in SmoothLingua branch work "1"
    And I return to the "second" SmoothLingua learner session
    And I resend the SmoothLingua swap form "before reset"
    Then the SmoothLingua composition "Pair A" should show pass "1" as "complete"
    And SmoothLingua swap for "Pair A" should be available
    When I confirm SmoothLingua swap for "Pair A" with "pointer"
    Then the SmoothLingua composition "Pair A" should show "Confirmation accepted. Waiting for the other participants."
    When I return to the "first" SmoothLingua learner session
    And I reload the page
    And I confirm SmoothLingua swap for "Pair A" with "pointer"
    Then the SmoothLingua composition "Pair A" should show pass "2" as "incomplete"

  @javascript @accessibility @sl_assignment_r5
  Scenario: Keyboard confirmation and replay advances once and retires the old branch URLs
    Given I log in as "teacher"
    And I open the SmoothLingua "speech" assignments page for "CAMP"
    And I set the field "Select Survey routes" to "1"
    And I set the field "Swap roles" to "1"
    And I preview SmoothLingua "Replace groups" in "Pair" mode for "Pair A,Pair B"
    And I press "Apply changes"
    And I log out
    And I am on the "Survey" "smoothlingua activity" page logged in as "robin"
    And I choose and remember the SmoothLingua read for composition "Pair A"
    And I submit "red" in SmoothLingua branch work "1"
    And I bookmark the current SmoothLingua branch resources
    And I remember the SmoothLingua composition "Pair A" as "before exchange"
    And I use "Redo" in SmoothLingua branch work "1"
    And I enter "Outdated work" in SmoothLingua branch work "1"
    And I interrupt the next SmoothLingua submission "before delivery"
    And I use "Done" in SmoothLingua branch work "1"
    And I remember the blocked submission for the current SmoothLingua branch
    And I open the same SmoothLingua activity in a separate Moodle session for "wren"
    And I choose the SmoothLingua composition "Pair A"
    And I submit "red" in SmoothLingua branch work "1"
    And I return to the "first" SmoothLingua learner session
    And I reload the page
    And I remember the SmoothLingua swap form for "Pair A" as "first confirmation"
    When I confirm SmoothLingua swap for "Pair A" with "Enter"
    Then the SmoothLingua composition "Pair A" should show "Confirmation accepted. Waiting for the other participants."
    And the SmoothLingua exchange notice should be announced with focus on "Pair A"
    When I resend the SmoothLingua swap form "first confirmation"
    Then the SmoothLingua composition "Pair A" should show pass "1" as "complete"
    When I return to the "second" SmoothLingua learner session
    And I reload the page
    And I confirm SmoothLingua swap for "Pair A" with "Enter"
    Then the SmoothLingua composition "Pair A" should show pass "2" as "incomplete"
    When I return to the "first" SmoothLingua learner session
    And I resend the SmoothLingua swap form "first confirmation"
    Then the SmoothLingua composition "Pair A" should show pass "2" as "incomplete"
    And the SmoothLingua composition "Pair A" should have the next role after "before exchange" in "North,South"
    And the bookmarked SmoothLingua branch resources should be denied
    And the remembered SmoothLingua read should omit the old branch
    And the blocked SmoothLingua submission should be rejected
    And I open my SmoothLingua work history
    And I remember the SmoothLingua work history link for "Pair A"
    And my remembered SmoothLingua work history should show "red"

  @javascript @sl_assignment_r6
  Scenario: Renaming keeps the cycle while deleting the group or disabling group mode revokes old forms
    Given the following SmoothLingua lesson "Second survey" is published in "CAMP":
      | id       | parent   | type     | title                | answer |
      | routes   |          | variants | Second survey routes |        |
      | north    | routes   | variant  | North                |        |
      | northjob | north    | task     | North practice       |        |
      | northq   | northjob | question | What colour is used? | red    |
      | south    | routes   | variant  | South                |        |
      | southjob | south    | task     | South practice       |        |
      | southq   | southjob | question | What colour is used? | red    |
    And the SmoothLingua lesson "Second survey" has group mode "Visible groups"
    And I log in as "teacher"
    And I open the SmoothLingua "speech" assignments page for "CAMP"
    And I set the field "Select Survey routes" to "1"
    And I set the field "Swap roles" to "1"
    And I preview SmoothLingua "Replace groups" in "Pair" mode for "Pair A"
    And I press "Apply changes"
    And I open the SmoothLingua "speech" assignments page for "CAMP"
    And I set the field "Select Second survey routes" to "1"
    And I set the field "Swap roles" to "1"
    And I preview SmoothLingua "Replace groups" in "Pair" mode for "Pair B"
    And I press "Apply changes"
    And I log out
    And I am on the "Survey" "smoothlingua activity" page logged in as "wren"
    And I choose the SmoothLingua composition "Pair A"
    And I submit "red" in SmoothLingua branch work "1"
    And I log out
    And I am on the "Second survey" "smoothlingua activity" page logged in as "jay"
    And I choose the SmoothLingua composition "Pair B"
    And I submit "red" in SmoothLingua branch work "1"
    And I log out
    And I am on the "Survey" "smoothlingua activity" page logged in as "robin"
    And I choose the SmoothLingua composition "Pair A"
    And I submit "red" in SmoothLingua branch work "1"
    And I reload the page
    And I remember the SmoothLingua composition "Pair A" as "before rename"
    When Moodle renames group "Pair A" to "Orchard pair" in course "CAMP"
    And I reload the page
    Then the SmoothLingua composition "Orchard pair" should match "before rename"
    And SmoothLingua swap for "Orchard pair" should be available
    And I remember the SmoothLingua swap form for "Orchard pair" as "before deletion"
    When Moodle deletes group "Orchard pair" in course "CAMP"
    And I resend the SmoothLingua swap form "before deletion"
    Then the stale SmoothLingua swap should explain how to reopen the lesson
    And I should see "Shared instructions"
    And SmoothLingua swap for "Orchard pair" should be unavailable
    When I am on the "Second survey" "smoothlingua activity" page
    And I choose the SmoothLingua composition "Pair B"
    And I submit "red" in SmoothLingua branch work "1"
    And I reload the page
    And I remember the SmoothLingua swap form for "Pair B" as "before no groups"
    And the SmoothLingua lesson "Second survey" has group mode "No groups"
    And I resend the SmoothLingua swap form "before no groups"
    Then the stale SmoothLingua swap should explain how to reopen the lesson
    And "North" "button" should exist
    And "South" "button" should exist
    And SmoothLingua swap for "Pair B" should be unavailable
    And I log out
    And I log in as "teacher"
    And I open the SmoothLingua "speech" assignments page for "CAMP"
    And I should see "Needs reassignment" in the "Survey routes" "table_row"
    And I should see "Pair" in the "Second survey routes" "table_row"
    And I should see "Effective mode: Individual" in the "Second survey routes" "table_row"
