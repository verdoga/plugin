@mod_smoothlingua @mod_smoothlingua_manualreview
Feature: Accepted work, confirmations and exact history

  Background:
    Given the following "courses" exist:
      | shortname | fullname        |
      | C         | Review workshop |
    And the following "users" exist:
      | username | firstname | lastname |
      | a        | Ada       | Author   |
      | p        | Pat       | Peer     |
      | q        | Quinn     | Peer     |
      | t        | Terry     | Teacher  |
      | v        | Val       | Teacher  |
      | e        | Ellis     | Editor   |
    And the following "course enrolments" exist:
      | user | course | role           |
      | a    | C      | student        |
      | p    | C      | student        |
      | q    | C      | student        |
      | t    | C      | teacher        |
      | v    | C      | teacher        |
      | e    | C      | editingteacher |
    And the following "groups" exist:
      | course | name   | idnumber |
      | C      | Pair P | pairp    |
      | C      | Pair Q | pairq    |
      | C      | Twin P | twinp    |
    And the following "group members" exist:
      | group | user |
      | pairp | a    |
      | pairp | p    |
      | pairq | a    |
      | pairq | q    |
      | twinp | a    |
      | twinp | p    |

  @javascript
  Scenario: 02 A real mixed final at exactly fifty percent is reviewable
    Given the following SmoothLingua lesson "L" is published in "C":
      | id      | parent  | type     | title               | answer |
      | staged  |         | task     | Practice draft      |        |
      | interim | staged  | step     | Intermediate step   |        |
      | draft   | interim | question | First draft prompt  |        |
      | final   | staged  | step     | Last step           |        |
      | last    | final   | question | Last draft prompt   |        |
      | mixed   |         | task     | Mixed               |        |
      | first   | mixed   | question | First manual prompt |        |
      | second  | mixed   | question | Other manual prompt |        |
      | check1  | mixed   | question | First checked item  | cedar  |
      | check2  | mixed   | question | Other checked item  | cedar  |
    And I log in as "e"
    And I open SmoothLingua review settings for "C"
    And I save SmoothLingua review settings with peer "1" and teacher "0"
    And I open the SmoothLingua "peer" assignments page for "C"
    And I use "Add" for SmoothLingua peer group "Pair P"
    And I log out
    And I am on the "L" "smoothlingua activity" page logged in as "a"
    And I open SmoothLingua work "staged"
    When I enter "DRAFT-02" in input "1" of SmoothLingua node "draft"
    And I activate "Done step" in SmoothLingua work "interim"
    Then "Done step" should be available in SmoothLingua work "final"
    When I run all adhoc tasks
    And I log out
    And I log in as "p"
    And I open the SmoothLingua peer queue for "C"
    Then the SmoothLingua queued reviews are ""
    When I log out
    And I am on the "L" "smoothlingua activity" page logged in as "a"
    And I open SmoothLingua work "mixed"
    And I enter "FIRST-02" in input "1" of SmoothLingua node "first"
    And I enter "cedar" in input "1" of SmoothLingua node "check1"
    And I enter "willow" in input "1" of SmoothLingua node "check2"
    And I activate "Done" in SmoothLingua work "mixed"
    And "Redo" should be available in SmoothLingua work "mixed"
    And "[data-sl-node-source='mixed'][data-sl-work-owner]:not([aria-busy='true'])" "css_element" should exist
    And I run all adhoc tasks
    And I reload the page
    And I open SmoothLingua work "mixed"
    And I open SmoothLingua information for "mixed"
    Then SmoothLingua work "mixed" should show the score "1 of 2 correct (50.00%)"
    And SmoothLingua work "mixed" should be not completed
    And SmoothLingua review stage "Peer review" shows "Pending"
    And I remember the SmoothLingua link "View review details" as "mixed details"
    When I log out
    And I log in as "p"
    And I open the SmoothLingua peer queue for "C"
    Then the SmoothLingua queued reviews are "Mixed"
    When I follow "Open review for Mixed"
    And I remember the current SmoothLingua review address as "mixed peer"
    And I open the SmoothLingua saved submission if linked
    Then I should see "First manual prompt"
    And I should see "Other manual prompt"
    And I should see "First checked item"
    And I should see "Other checked item"
    And I should see "FIRST-02"
    And I should see "No answer submitted"
    And the SmoothLingua page shows a score of "50" percent
    When I visit the remembered SmoothLingua review address "mixed peer"
    And I enter the exact SmoothLingua review comment:
      """
      Clear <b>line</b> & more
      Next
      """
    And I press "Confirm review"
    Then I should see "Review confirmed."
    When I log out
    And I am on the "L" "smoothlingua activity" page logged in as "a"
    And I open SmoothLingua work "mixed"
    And I open SmoothLingua information for "mixed"
    Then SmoothLingua review stage "Peer review" shows "Reviewed"
    And SmoothLingua work "mixed" should show the score "1 of 2 correct (50.00%)"
    And SmoothLingua work "mixed" should be not completed
    When I follow "View review details"
    Then the current SmoothLingua review address matches "mixed details"
    And I should see "FIRST-02"
    And the SmoothLingua review receipt from "Pat Peer" as "Peer reviewer" has exact plain text:
      """
      Clear <b>line</b> & more
      Next
      """

  Scenario: 03 Automatic and action-only submissions stay out of the teacher queue
    Given the following SmoothLingua lesson "L" is published in "C":
      | id     | parent | type     | title             | answer |
      | auto   |        | task     | Auto              |        |
      | key    | auto   | question | Automatic item    | cedar  |
      | action |        | task     | Action            |        |
      | info   | action | text     | Read this message |        |
      | mixed  |        | task     | Mixed pass        |        |
      | m1     | mixed  | question | Checked one       | cedar  |
      | m2     | mixed  | question | Checked two       | cedar  |
      | m3     | mixed  | question | Checked three     | cedar  |
      | m4     | mixed  | question | Checked four      | cedar  |
      | mtext  | mixed  | question | Text response     |        |
    And I log in as "e"
    And I open SmoothLingua review settings for "C"
    And I save SmoothLingua review settings with peer "0" and teacher "1"
    And "a" submits SmoothLingua task "auto" in "L" as "auto":
      | field | value |
      | key   | cedar |
    And "a" submits SmoothLingua task "action" in "L" without input as "action"
    And "a" submits SmoothLingua task "mixed" in "L" as "mixed":
      | field | value   |
      | m1    | cedar   |
      | m2    | cedar   |
      | m3    | cedar   |
      | m4    | willow  |
      | mtext | TEXT-03 |
    And I run all adhoc tasks
    When I log out
    And I log in as "t"
    And I open the SmoothLingua teacher queue for "C"
    Then the SmoothLingua queued reviews are "Mixed pass"
    When I follow "Open review for Mixed pass"
    And I remember the current SmoothLingua review address as "mixed teacher"
    And I open the SmoothLingua saved submission if linked
    Then I should see "TEXT-03"
    And the SmoothLingua page shows a score of "75" percent
    When I visit the remembered SmoothLingua review address "mixed teacher"
    And I press "Confirm review"
    Then I should see "Review confirmed."
    And the SmoothLingua queued reviews are ""
    When I log out
    And I log in as "a"
    And I open the accepted SmoothLingua history for "mixed"
    Then the SmoothLingua page shows a score of "75" percent
    And I should see "Completed"
    And SmoothLingua review stage "Teacher review" shows "Reviewed"
    And the SmoothLingua review receipts are:
      | reviewer      | role             | comment |
      | Terry Teacher | Teacher reviewer |         |
    When I open the accepted SmoothLingua history for "auto"
    Then I should see "Completed"
    And I should not see "Review result" in the "#region-main" "css_element"
    When I open the accepted SmoothLingua history for "action"
    Then I should see "Completed"
    And I should not see "Review result" in the "#region-main" "css_element"

  Scenario: 04 Each peer confirms the same work once before both teachers see one shared position
    Given the following SmoothLingua lesson "L" is published in "C":
      | id     | parent | type     | title             |
      | report |        | task     | Report            |
      | body   | report | question | Write your report |
    And I log in as "e"
    And I open SmoothLingua review settings for "C"
    And I save SmoothLingua review settings with peer "1" and teacher "1"
    And I open the SmoothLingua "peer" assignments page for "C"
    And I use "Add" for SmoothLingua peer group "Pair P"
    And I use "Add" for SmoothLingua peer group "Pair Q"
    And I follow "Section: General"
    And I follow "Lesson: L"
    And I follow "Task: Report"
    And I use "Add" for SmoothLingua peer group "Twin P"
    And "a" submits SmoothLingua task "report" in "L" as "report":
      | field | value   |
      | body  | BODY-04 |
    And I run all adhoc tasks
    When I log out
    And I log in as "p"
    And I open the SmoothLingua peer queue for "C"
    Then the SmoothLingua queued reviews are "Report"
    And I remember the SmoothLingua queue link for "Report" as "p report"
    When I log out
    And I log in as "q"
    And I open the SmoothLingua peer queue for "C"
    Then the SmoothLingua queued reviews are "Report"
    And I remember the SmoothLingua queue link for "Report" as "q report"
    And SmoothLingua links "p report" and "q report" identify the same work and different positions
    When I log out
    And I log in as "t"
    And I open the SmoothLingua teacher queue for "C"
    Then the SmoothLingua queued reviews are ""
    When I log out
    And I log in as "p"
    And I visit the remembered SmoothLingua review address "p report"
    And I set the field "Comment (optional)" to "NOTE-P-04"
    And I press "Confirm review"
    Then I should see "Review confirmed."
    And the SmoothLingua queued reviews are ""
    When I log out
    And I log in as "q"
    And I open the SmoothLingua peer queue for "C"
    Then the SmoothLingua queued reviews are "Report"
    And I remember the SmoothLingua queue link for "Report" as "q after p"
    And SmoothLingua links "q report" and "q after p" identify the same work and same position
    When I log out
    And I log in as "a"
    And I open the accepted SmoothLingua history for "report"
    Then SmoothLingua review stage "Peer review" shows "Pending"
    And SmoothLingua review stage "Teacher review" shows "Waiting"
    And I should see "Waiting for required peer reviews."
    When I log out
    And I log in as "t"
    And I open the SmoothLingua teacher queue for "C"
    Then the SmoothLingua queued reviews are ""
    And the SmoothLingua teacher variant of review address "p report" should deny access without exposing "BODY-04"
    When I log out
    And I log in as "q"
    And I visit the remembered SmoothLingua review address "q report"
    And I set the field "Comment (optional)" to "NOTE-Q-04"
    And I press "Confirm review"
    And I log out
    And I log in as "t"
    And I open the SmoothLingua teacher queue for "C"
    Then the SmoothLingua queued reviews are "Report"
    And I remember the SmoothLingua queue link for "Report" as "t report"
    When I log out
    And I log in as "v"
    And I open the SmoothLingua teacher queue for "C"
    Then the SmoothLingua queued reviews are "Report"
    And I remember the SmoothLingua queue link for "Report" as "v report"
    And SmoothLingua links "t report" and "v report" identify the same work and same position
    And SmoothLingua links "p report" and "t report" identify the same work and different positions
    When I log out
    And I log in as "t"
    And I visit the remembered SmoothLingua review address "t report"
    Then the SmoothLingua review receipts are:
      | reviewer   | role          | comment   |
      | Pat Peer   | Peer reviewer | NOTE-P-04 |
      | Quinn Peer | Peer reviewer | NOTE-Q-04 |
    When I open the SmoothLingua saved submission if linked
    Then I should see "BODY-04"
    When I visit the remembered SmoothLingua review address "t report"
    And I set the field "Comment (optional)" to "FINAL-04"
    And I press "Confirm review"
    Then I should see "Review confirmed."
    When I log out
    And I log in as "v"
    And I open the SmoothLingua teacher queue for "C"
    Then the SmoothLingua queued reviews are ""
    And the SmoothLingua review address "v report" should deny access without exposing "BODY-04"
    When I log out
    And I log in as "a"
    And I open the accepted SmoothLingua history for "report"
    Then SmoothLingua review stage "Peer review" shows "Reviewed"
    And SmoothLingua review stage "Teacher review" shows "Reviewed"
    And the SmoothLingua review receipts are:
      | reviewer      | role             | comment   |
      | Pat Peer      | Peer reviewer    | NOTE-P-04 |
      | Quinn Peer    | Peer reviewer    | NOTE-Q-04 |
      | Terry Teacher | Teacher reviewer | FINAL-04  |

  @javascript
  Scenario: 05 Reposting the same original teacher form is idempotent and edits conflict
    Given the following SmoothLingua lesson "L" is published in "C":
      | id   | parent | type     | title           |
      | memo |        | task     | Memo            |
      | body | memo   | question | Write your memo |
    And I log in as "e"
    And I open SmoothLingua review settings for "C"
    And I save SmoothLingua review settings with peer "0" and teacher "1"
    And "a" submits SmoothLingua task "memo" in "L" as "memo":
      | field | value   |
      | body  | MEMO-05 |
    And I run all adhoc tasks
    And I log out
    And I log in as "v"
    And I open the SmoothLingua teacher queue for "C"
    And the SmoothLingua queued reviews are "Memo"
    And I log out
    And I log in as "t"
    And I open the SmoothLingua teacher queue for "C"
    And I follow "Open review for Memo"
    And I open a tab named "first" on the current page
    And "Confirm review" "button" should exist
    And I open a tab named "second" on the current page
    And "Confirm review" "button" should exist
    And I open a tab named "third" on the current page
    And "Confirm review" "button" should exist
    When I switch to "first" window
    And I press "Confirm review"
    Then I should see "Review confirmed."
    When I switch to "second" window
    And I press "Confirm review"
    Then I should see "Your review was already confirmed."
    When I switch to "third" window
    And I set the field "Comment (optional)" to "LATE-05"
    And I press "Confirm review"
    Then I should see "This review could not be submitted. The saved result has not changed."
    And the SmoothLingua queued reviews are ""
    When I log out
    And I log in as "v"
    And I open the SmoothLingua teacher queue for "C"
    Then the SmoothLingua queued reviews are ""
    When I log out
    And I log in as "a"
    And I open the accepted SmoothLingua history for "memo"
    Then the SmoothLingua review receipts are:
      | reviewer      | role             | comment |
      | Terry Teacher | Teacher reviewer |         |
    And I should not see "LATE-05"

  @mod_smoothlingua_reviewrace
  Scenario: 15 One teacher wins a simultaneous confirmation and the other is safely denied
    Given the following SmoothLingua lesson "L" is published in "C":
      | id      | parent  | type     | title             |
      | contest |         | task     | Shared report     |
      | body    | contest | question | Write your report |
    And I log in as "e"
    And I open SmoothLingua review settings for "C"
    And I save SmoothLingua review settings with peer "0" and teacher "1"
    And "a" submits SmoothLingua task "contest" in "L" as "contested":
      | field | value   |
      | body  | BODY-15 |
    And I run all adhoc tasks
    And I log out
    And I log in as "t"
    When the teachers concurrently confirm SmoothLingua work "Shared report" in "C":
      | username | comment   |
      | t        | TERRY-15  |
      | v        | VAL-15    |
    Then the SmoothLingua queued reviews are ""
    When I log out
    And I log in as "a"
    And I open the accepted SmoothLingua history for "contested"
    Then SmoothLingua review stage "Teacher review" shows "Reviewed"
    And the author sees only the winning SmoothLingua confirmation

  @sl_q02
  Scenario: 10 Draft redo preserves the old review until final acceptance replaces it
    Given the following SmoothLingua lesson "L" is published in "C":
      | id     | parent | type     | title             |
      | report |        | task     | Report            |
      | body   | report | question | Write your report |
    And I log in as "e"
    And I open SmoothLingua review settings for "C"
    And I save SmoothLingua review settings with peer "1" and teacher "1"
    And I open the SmoothLingua "peer" assignments page for "C"
    And I use "Add" for SmoothLingua peer group "Pair P"
    And "a" submits SmoothLingua task "report" in "L" as "old":
      | field | value  |
      | body  | OLD-10 |
    And I run all adhoc tasks
    And I log out
    And I log in as "p"
    And I open the SmoothLingua peer queue for "C"
    And I remember the SmoothLingua queue link for "Report" as "peer old"
    And I follow "Open review for Report"
    And I set the field "Comment (optional)" to "NOTE-OLD-10"
    And I press "Confirm review"
    And I log out
    And I log in as "a"
    And I open the accepted SmoothLingua history for "old"
    And I remember the current SmoothLingua review address as "old author"
    And I save the author result for SmoothLingua review "peer old" as "old exact result"
    And I log out
    And I log in as "t"
    And I open the SmoothLingua teacher queue for "C"
    And I remember the SmoothLingua queue link for "Report" as "teacher old"
    And I follow "Open review for Report"
    And I retain the current SmoothLingua confirmation form
    When "a" starts a SmoothLingua redo of task "report" in "L" as "new":
      | field | value  |
      | body  | NEW-10 |
    And I open the SmoothLingua teacher queue for "C"
    Then the SmoothLingua queued reviews are "Report"
    And I remember the SmoothLingua queue link for "Report" as "teacher after draft"
    And SmoothLingua links "teacher old" and "teacher after draft" identify the same work and same position
    When "a" submits the retained SmoothLingua draft "new"
    And I run all adhoc tasks
    And I submit the retained SmoothLingua confirmation with "OBSOLETE-10"
    Then I should see "This submission has been replaced."
    And the SmoothLingua queued reviews are ""
    When I log out
    And I log in as "p"
    And I open the SmoothLingua peer queue for "C"
    Then the SmoothLingua queued reviews are "Report"
    And I remember the SmoothLingua queue link for "Report" as "peer new"
    And SmoothLingua links "peer old" and "peer new" identify different work and different positions
    When I follow "Open review for Report"
    And I open the SmoothLingua saved submission if linked
    Then I should see "NEW-10"
    And I should not see "OLD-10"
    When I log out
    And I log in as "t"
    Then the SmoothLingua teacher variant of review address "peer new" should deny access without exposing "NEW-10"
    When I log out
    And I log in as "p"
    And I visit the remembered SmoothLingua review address "peer new"
    And I set the field "Comment (optional)" to "NOTE-NEW-10"
    And I press "Confirm review"
    And I log out
    And I log in as "t"
    And I open the SmoothLingua teacher queue for "C"
    Then the SmoothLingua queued reviews are "Report"
    When I follow "Open review for Report"
    Then the SmoothLingua review receipts are:
      | reviewer | role          | comment     |
      | Pat Peer | Peer reviewer | NOTE-NEW-10 |
    And the SmoothLingua review address "teacher old" should deny access without exposing "OBSOLETE-10,OLD-10"
    When I remember the current SmoothLingua review address as "teacher new"
    And I save the author result for SmoothLingua review "teacher new" as "new exact result"
    And I press "Confirm review"
    Then I should see "Review confirmed."
    When I log out
    And I log in as "a"
    And I open the accepted SmoothLingua history for "new"
    Then I should see "NEW-10"
    And the SmoothLingua review receipts are:
      | reviewer      | role             | comment     |
      | Pat Peer      | Peer reviewer    | NOTE-NEW-10 |
      | Terry Teacher | Teacher reviewer |             |
    And I should not see "OBSOLETE-10"
    And I should not see "OLD-10"
    When I visit the remembered SmoothLingua review address "old author"
    Then I should see "OLD-10"
    And I should see "Replaced"
    And the SmoothLingua review receipts are:
      | reviewer | role          | comment     |
      | Pat Peer | Peer reviewer | NOTE-OLD-10 |
    And I should not see "OBSOLETE-10"
    And I should not see "NEW-10"
    When I visit the remembered SmoothLingua review address "old exact result"
    Then SmoothLingua review stage "Peer review" shows "Reviewed"
    And I should see "NOTE-OLD-10"
    And I should not see "NOTE-NEW-10"
    When I visit the remembered SmoothLingua review address "new exact result"
    Then SmoothLingua review stage "Teacher review" shows "Reviewed"
    And I should see "NOTE-NEW-10"
    And I should not see "NOTE-OLD-10"
    When I log out
    And I log in as "q"
    Then the SmoothLingua review address "old author" should deny access without exposing "OLD-10,NEW-10"
    And the SmoothLingua review address "new exact result" should deny access without exposing "NOTE-NEW-10"

  @sl_q01 @javascript
  Scenario Outline: Q01 The author and each authorized reviewer read the exact accepted written response
    Given SmoothLingua recipient "a" uses language "<locale>"
    And the SmoothLingua submission fixture "answer-editor" is published as "Editor notebook" in course "C"
    And I log in as "e"
    And I open SmoothLingua review settings for "C"
    And I save SmoothLingua review settings with peer "1" and teacher "1"
    And I open the SmoothLingua "peer" assignments page for "C"
    And I use "Add" for SmoothLingua peer group "Pair P"
    And I log out
    And I log in as "a"
    And I choose the Moodle answer editor "<editor>"
    And I am on the "Editor notebook" "smoothlingua activity" page
    And I open SmoothLingua work "editor-owner"
    Then "html[lang='<locale>']" "css_element" should exist
    When I write the "<editor>" SmoothLingua answer in node "editor-note"
    And I replace the SmoothLingua answer in node "editor-empty" with:
      """
      Temporary response
      """
    And I clear the SmoothLingua answer in node "editor-empty"
    And the SmoothLingua answer draft in "editor-empty" should be ""
    And I enter "cedar" in input "1" of SmoothLingua node "editor-question"
    And I enter "one" in input "1" of SmoothLingua node "editor-inline"
    And I submit the SmoothLingua editor work "editor-owner" using "submit"
    Then SmoothLingua node "editor-note" should render the accepted "<editor>" answer
    And SmoothLingua node "editor-empty" should render the accepted "empty" answer
    And "[data-sl-node-source='editor-owner'] button[data-sl-work-action='redo']:enabled" "css_element" should exist
    And "[data-sl-node-source='editor-owner'] button[data-sl-work-action='submit']" "css_element" should not exist
    And "[data-sl-node-source='editor-owner'] [data-sl-work-feedback]:not([hidden])" "css_element" should not exist
    When I reload the page
    And I open the latest SmoothLingua answer history for "editor-owner"
    And I remember the current SmoothLingua review address as "author journal"
    Then the SmoothLingua history should render the "<editor>" answer
    And the SmoothLingua history distinguishes an empty written answer from "<omitted>"
    And "#region-main textarea[data-sl-answer-editor]" "css_element" should not exist
    When I run all adhoc tasks
    And I log out
    And I log in as "p"
    And I open the SmoothLingua peer queue for "C"
    And I follow "Open review for Journal"
    And I remember the current SmoothLingua review address as "peer journal"
    And I open the SmoothLingua saved submission
    And I remember the current SmoothLingua review address as "peer journal history"
    Then the SmoothLingua history should render the "<editor>" answer
    And the SmoothLingua history distinguishes an empty written answer from "No answer submitted"
    And "#region-main textarea[data-sl-answer-editor]" "css_element" should not exist
    When I visit the remembered SmoothLingua review address "peer journal"
    And I press "Confirm review"
    Then I should see "Review confirmed."
    When I log out
    And I log in as "t"
    And I open the SmoothLingua teacher queue for "C"
    And I follow "Open review for Journal"
    And I remember the current SmoothLingua review address as "teacher journal"
    And I open the SmoothLingua saved submission
    And I remember the current SmoothLingua review address as "teacher journal history"
    Then the SmoothLingua history should render the "<editor>" answer
    And the SmoothLingua history distinguishes an empty written answer from "No answer submitted"
    And "#region-main textarea[data-sl-answer-editor]" "css_element" should not exist
    When I visit the remembered SmoothLingua review address "teacher journal"
    And I press "Confirm review"
    Then I should see "Review confirmed."
    When I log out
    And I log in as "q"
    Then the SmoothLingua review address "author journal" should deny access without exposing "Second paragraph,List item"
    And the SmoothLingua review address "peer journal history" should deny access without exposing "Second paragraph,List item"
    And the SmoothLingua review address "teacher journal history" should deny access without exposing "Second paragraph,List item"

    Examples:
      | editor          | locale | omitted             |
      | TinyMCE         | ru     | Ответ не сдан       |
      | Plain text area | en     | No answer submitted |
