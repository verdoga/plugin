@mod_smoothlingua @mod_smoothlingua_submission @javascript
Feature: Step transitions preserve the current work until a final Moodle submission

  Background:
    Given the following "courses" exist:
      | fullname    | shortname | format | enablecompletion |
      | Step course | STEPS     | topics | 1                |
    And the following "users" exist:
      | username | firstname | lastname |
      | robin    | Robin     | Reed     |
      | teacher  | Morgan    | Moss     |
    And the following "course enrolments" exist:
      | user    | course | role           |
      | robin   | STEPS  | student        |
      | teacher | STEPS  | editingteacher |
    And the SmoothLingua submission fixture "steps" is published as "Step practice" in course "STEPS"

  @b17
  Scenario: An intermediate result at half unlocks its own Answers and a redo, and a pass waits for Next step
    Given SmoothLingua activity "SLS1" uses automatic completion for "all tasks"
    And I am on the "SLS1" "activity" page logged in as "robin"
    And I open SmoothLingua work "intermediate-owner"
    And the authenticated SmoothLingua document and player data should omit:
      | First step author key     |
      | Whole exercise author key |
      | Next prompt               |
    When I enter "cedar" in input "1" of SmoothLingua node "middle-1"
    And I enter "cedar" in input "1" of SmoothLingua node "middle-2"
    And I activate "Done step" in SmoothLingua work "intermediate-first"
    Then SmoothLingua work "intermediate-first" should show the score "2 of 4 correct (50.00%)"
    And "Redo step" should be available in SmoothLingua work "intermediate-first"
    And SmoothLingua has "0" submitted attempts for "robin" in activity "SLS1"
    And the SmoothLingua text feedback should match:
      | node     | input | value | mark    |
      | middle-1 | 1     | cedar | Correct |
      | middle-2 | 1     | cedar | Correct |
      | middle-3 | 1     |       | Missing |
      | middle-4 | 1     |       | Missing |
    And "Next step" should be unavailable in SmoothLingua work "intermediate-first"
    And SmoothLingua node "intermediate-second" should be hidden
    And I open the SmoothLingua Answers "intermediate-key"
    And I should see "First step author key"
    And I should not see "Whole exercise author key"
    When I activate "Redo step" in SmoothLingua work "intermediate-first"
    Then SmoothLingua input "1" of "middle-1" should be editable with value ""
    And SmoothLingua node "middle-1" should have no feedback marks
    And SmoothLingua node "middle-3" should have no feedback marks
    And SmoothLingua node "intermediate-key" should be hidden
    And SmoothLingua work "intermediate-first" should have no score
    When I enter "cedar" in input "1" of SmoothLingua node "middle-1"
    And I enter "cedar" in input "1" of SmoothLingua node "middle-2"
    And I enter "cedar" in input "1" of SmoothLingua node "middle-3"
    And I activate "Done step" in SmoothLingua work "intermediate-first"
    Then SmoothLingua work "intermediate-first" should show the score "3 of 4 correct (75.00%)"
    And SmoothLingua node "intermediate-second" should be hidden
    When I activate "Next step" in SmoothLingua work "intermediate-first"
    Then SmoothLingua step "intermediate-second" should own the focus
    And SmoothLingua input "1" of "middle-1" should be read-only with value "cedar"
    And "Done step" should be available in SmoothLingua work "intermediate-second"
    And SmoothLingua has "0" submitted attempts for "robin" in activity "SLS1"
    When I log out
    And I am on the "Step course" course page logged in as "teacher"
    Then "Robin Reed" user has not completed "Step practice" activity

  @b18
  Scenario: A successful last checked step saves both steps in a single attempt
    Given I am on the "SLS1" "activity" page logged in as "robin"
    And I open SmoothLingua work "final-owner"
    And I should see "Common instruction"
    When I enter "cedar" in input "1" of SmoothLingua node "final-start"
    And I activate "Done step" in SmoothLingua work "final-first"
    Then "Done step" should be available in SmoothLingua work "final-last"
    And "Next step" should be unavailable in SmoothLingua work "final-first"
    And SmoothLingua input "1" of "final-start" should be read-only with value "cedar"
    And SmoothLingua has "0" submitted attempts for "robin" in activity "SLS1"
    When I enter "cedar" in input "1" of SmoothLingua node "final-left"
    And I activate "Done step" in SmoothLingua work "final-last"
    Then SmoothLingua work "final-last" should show the score "1 of 2 correct (50.00%)"
    And "Redo step" should be available in SmoothLingua work "final-last"
    And the SmoothLingua text feedback should match:
      | node        | input | value | mark    |
      | final-left  | 1     | cedar | Correct |
      | final-right | 1     |       | Missing |
    And "Done exercise" should be unavailable in SmoothLingua work "final-owner"
    And I open the SmoothLingua Answers "final-step-key"
    And I should see "Last step author key"
    And I should not see "Final exercise author key"
    And SmoothLingua has "0" submitted attempts for "robin" in activity "SLS1"
    When I activate "Redo step" in SmoothLingua work "final-last"
    Then SmoothLingua input "1" of "final-left" should be editable with value ""
    And SmoothLingua node "final-left" should have no feedback marks
    And SmoothLingua node "final-right" should have no feedback marks
    And SmoothLingua node "final-step-key" should be hidden
    When I enter "cedar" in input "1" of SmoothLingua node "final-left"
    And I enter "cedar" in input "1" of SmoothLingua node "final-right"
    And I observe SmoothLingua submission requests
    And I activate "Done step" in SmoothLingua work "final-last"
    Then SmoothLingua work "final-owner" should be completed
    And SmoothLingua work "final-owner" should show the score "3 of 3 correct (100.00%)"
    And "Redo exercise" should be available in SmoothLingua work "final-owner"
    And "Done exercise" should be unavailable in SmoothLingua work "final-owner"
    And I open the SmoothLingua Answers "final-exercise-key"
    And I should see "Final exercise author key"
    And SmoothLingua has "1" submitted attempts for "robin" in activity "SLS1"
    And the browser should have made "1" SmoothLingua submission requests
    When I reload the page
    And I open SmoothLingua work "final-owner"
    Then SmoothLingua input "1" of "final-start" should be read-only with value "cedar"
    And SmoothLingua work "final-owner" should show the score "3 of 3 correct (100.00%)"
    And SmoothLingua work "final-owner" should be completed
    And SmoothLingua node "final-left" should be hidden
    When I open SmoothLingua work "final-last"
    Then SmoothLingua input "1" of "final-left" should be read-only with value "cedar"
    And SmoothLingua input "1" of "final-right" should be read-only with value "cedar"
    And the SmoothLingua text feedback should match:
      | node        | input | value | mark    |
      | final-left  | 1     | cedar | Correct |
      | final-right | 1     | cedar | Correct |
    And I open the SmoothLingua Answers "final-step-key"
    And I should see "Last step author key"
    When I activate "Redo exercise" in SmoothLingua work "final-owner"
    Then "Done step" should be available in SmoothLingua work "final-first"
    And SmoothLingua node "final-last" should be hidden
    And SmoothLingua has "1" submitted attempts for "robin" in activity "SLS1"

  @b19
  Scenario: A free last step requires explicit final confirmation and an unfinished visit leaves no attempt
    Given I am on the "SLS1" "activity" page logged in as "robin"
    And I choose the Moodle plain text editor in my user preferences
    And I open "Step practice" with the SmoothLingua page query "pageid=main"
    And I open SmoothLingua work "free-owner"
    When I enter "cedar" in input "1" of SmoothLingua node "free-prior"
    And I activate "Done step" in SmoothLingua work "free-first"
    And "Done step" should be available in SmoothLingua work "free-last"
    And I open the SmoothLingua material for node "steps-audio"
    And I activate the Script disclosure in SmoothLingua node "steps-audio"
    And I start playback using the stock player on SmoothLingua node "steps-audio"
    And I enter "The free response" in input "1" of SmoothLingua node "free-last-input"
    And I activate "Done step" in SmoothLingua work "free-last"
    Then "Done exercise" should be available in SmoothLingua work "free-owner"
    And I open the SmoothLingua Answers "free-step-key"
    And I should see "Free step author key"
    And SmoothLingua work "free-last" should have no score
    And SmoothLingua input "1" of "free-last-input" should be read-only with value "The free response"
    And SmoothLingua node "free-last-input" should have no feedback marks
    And SmoothLingua has "0" submitted attempts for "robin" in activity "SLS1"
    When I activate "Redo step" in SmoothLingua work "free-last"
    Then "Done step" should be available in SmoothLingua work "free-last"
    And SmoothLingua input "1" of "free-prior" should be read-only with value "cedar"
    And the SmoothLingua native textarea in "Free confirmation" should contain exactly:
      """
      Start here:
      _____
      """
    And SmoothLingua node "free-step-key" should be hidden
    And the SmoothLingua Script for node "steps-audio" should be "collapsed"
    And SmoothLingua node "steps-audio" should be paused at zero
    When I enter "The free response" in input "1" of SmoothLingua node "free-last-input"
    And I activate "Done step" in SmoothLingua work "free-last"
    And "Done exercise" should be available in SmoothLingua work "free-owner"
    And I reload the page
    And I open SmoothLingua work "free-owner"
    Then "Done step" should be available in SmoothLingua work "free-first"
    And SmoothLingua node "free-last" should be hidden
    And SmoothLingua has "0" submitted attempts for "robin" in activity "SLS1"
    When I enter "cedar" in input "1" of SmoothLingua node "free-prior"
    And I activate "Done step" in SmoothLingua work "free-first"
    And I enter "The free response" in input "1" of SmoothLingua node "free-last-input"
    And I activate "Done step" in SmoothLingua work "free-last"
    And I open the SmoothLingua Answers "free-step-key"
    And I should see "Free step author key"
    And I activate "Done exercise" in SmoothLingua work "free-owner"
    Then SmoothLingua work "free-owner" should be completed
    And SmoothLingua work "free-owner" should show the score "1 of 1 correct (100.00%)"
    And SmoothLingua has "1" submitted attempts for "robin" in activity "SLS1"
    When I reload the page
    And I open SmoothLingua work "free-owner"
    Then SmoothLingua input "1" of "free-prior" should be read-only with value "cedar"
    And SmoothLingua work "free-owner" should show the score "1 of 1 correct (100.00%)"
    And SmoothLingua work "free-owner" should be completed
    And SmoothLingua node "free-last-input" should be hidden
    When I open SmoothLingua work "free-last"
    Then SmoothLingua input "1" of "free-last-input" should be read-only with value "The free response"
    And SmoothLingua node "free-last-input" should have no feedback marks
    When I open SmoothLingua work "empty-owner"
    And I activate "Done" in SmoothLingua work "empty-owner"
    Then SmoothLingua work "empty-owner" should be completed
    And SmoothLingua work "empty-owner" should have no score
    And SmoothLingua has "2" submitted attempts for "robin" in activity "SLS1"

  @b20 @work_variant
  Scenario: Switching a free route restores its own step and draft without moving another route's Answers
    Given the SmoothLingua submission fixture "work-variant" is published as "Free paths" in course "STEPS"
    And I am on the "SLF1" "activity" page logged in as "robin"
    And I open SmoothLingua work "neighbour-owner"
    And I enter "Independent draft" in input "1" of SmoothLingua node "neighbour-input"
    And I remember the live SmoothLingua field "Independent observation"
    And I open SmoothLingua work "route-owner"
    And I observe SmoothLingua submission requests
    When I press "Ridge route"
    And "Done step" should be available in SmoothLingua work "ridge-step"
    And I enter "willow" in input "1" of SmoothLingua node "ridge-input"
    And I press "Marsh route"
    Then "Done step" should be available in SmoothLingua work "marsh-step"
    And SmoothLingua node "ridge-step" should be hidden
    And SmoothLingua input "1" of "marsh-input" should be editable with value ""
    And "//button[@data-sl-tab][@aria-selected='true'][.//*[@data-sl-card-title-text][normalize-space(.)='Marsh route']]" "xpath_element" should be visible
    When I enter "Marsh draft" in input "1" of SmoothLingua node "marsh-input"
    And I press "Ridge route"
    Then "Done step" should be available in SmoothLingua work "ridge-step"
    And SmoothLingua input "1" of "ridge-input" should be editable with value "willow"
    And SmoothLingua node "marsh-step" should be hidden
    And the browser should have made "0" SmoothLingua submission requests
    And SmoothLingua has "0" submitted attempts for "robin" in activity "SLF1"
    When I activate "Done step" in SmoothLingua work "ridge-step"
    Then SmoothLingua work "ridge-step" should show the score "0 of 1 correct (0.00%)"
    And "Redo step" should be available in SmoothLingua work "ridge-step"
    And I open the SmoothLingua Answers "ridge-key"
    And I should see "Ridge author explanation"
    When I press "Marsh route"
    Then "Done step" should be available in SmoothLingua work "marsh-step"
    And "Redo step" should be unavailable in SmoothLingua work "marsh-step"
    And SmoothLingua input "1" of "marsh-input" should be editable with value "Marsh draft"
    And the authenticated SmoothLingua document and player data should omit:
      | Ridge author explanation |
      | Marsh author explanation |
    And the visible SmoothLingua field "Independent observation" should be the remembered DOM node
    And SmoothLingua input "1" of "neighbour-input" should be editable with value "Independent draft"
    And the browser should have made "1" SmoothLingua submission requests
    And SmoothLingua has "0" submitted attempts for "robin" in activity "SLF1"

  @sl_h01
  Scenario Outline: The strict threshold unlocks the next ordering without renumbering or premature praise
    Given the test user "robin" has Moodle profile language "<lang>"
    And the SmoothLingua submission fixture "step-awards" is published as "Step awards" in course "STEPS"
    And I log in as "robin"
    And I save my SmoothLingua profile navigation as "<mode>" through Moodle preferences
    And I open "Step awards" with the SmoothLingua page query "pageid=main"
    And I open SmoothLingua work "threshold-steps"
    Then the SmoothLingua document language should be "<lang>"
    And SmoothLingua ordering heading "threshold-order-one" should be "<task> 1" and no separate score
    And the authenticated SmoothLingua document and player data should omit:
      | Threshold step last |
    When I place original SmoothLingua items "1:1" in "threshold-order-one"
    And I activate "<step>" in SmoothLingua work "threshold-step-first"
    Then SmoothLingua work "threshold-step-first" should show the score "<half>"
    And "<redo>" should be available in SmoothLingua work "threshold-step-first"
    And SmoothLingua work "threshold-step-first" should have no perfect result
    When I activate "<redo>" in SmoothLingua work "threshold-step-first"
    Then SmoothLingua ordering heading "threshold-order-one" should be "<task> 1" and no separate score
    When I place original SmoothLingua items "1:1,2:2" in "threshold-order-one"
    And I activate "<step>" in SmoothLingua work "threshold-step-first"
    Then SmoothLingua work "threshold-step-first" should have no perfect result
    And SmoothLingua step "threshold-step-last" should own the focus
    And SmoothLingua ordering heading "threshold-order-two" should be "<task> 2" and no separate score
    And SmoothLingua has "0" submitted attempts for "robin" in activity "SLS2"
    When I place original SmoothLingua items "1:1,2:2" in "threshold-order-two"
    And I activate "<step>" in SmoothLingua work "threshold-step-last"
    Then SmoothLingua work "threshold-steps" should show the score "<final>"
    When I open SmoothLingua work "threshold-step-last"
    Then SmoothLingua ordering heading "threshold-order-two" should be "<task> 2 — <twothirds>" and no separate score
    And SmoothLingua work "threshold-steps" should have no perfect result
    And SmoothLingua has "1" submitted attempts for "robin" in activity "SLS2"

    Examples:
      | mode     | lang | step          | redo                 | task    | half                     | twothirds               | final                   |
      | contents | en   | Done step     | Redo step            | Task    | 1 of 2 correct (50.00%)  | 2 of 3 correct (66.67%) | 4 of 5 correct (80.00%) |
      | panel    | ru   | Завершить шаг | Выполнить шаг заново | Задание | Верно: 1 из 2 (50,00%)   | Верно: 2 из 3 (66,67%)   | Верно: 4 из 5 (80,00%)   |

  @sl_h02
  Scenario Outline: The final owner praises a positive exact sum and keeps step praise independent
    Given the SmoothLingua submission fixture "step-awards" is published as "Step awards" in course "STEPS"
    And I am on the "SLS2" "activity" page logged in as "robin"
    And I open SmoothLingua work "<owner>"
    When I enter "cedar" in input "1" of SmoothLingua node "<first1>"
    And I enter "cedar" in input "1" of SmoothLingua node "<first2>"
    And I enter "cedar" in input "1" of SmoothLingua node "<first3>"
    And I enter "<fourth>" in input "1" of SmoothLingua node "<first4>"
    And I activate "Done step" in SmoothLingua work "<first>"
    Then SmoothLingua work "<first>" should have no perfect result
    When I advance SmoothLingua work "<first>" to "<last>" if a next step is offered
    And I enter "cedar" in input "1" of SmoothLingua node "<last1>"
    And I enter "cedar" in input "1" of SmoothLingua node "<last2>"
    And I activate "Done step" in SmoothLingua work "<last>"
    And I finish SmoothLingua work "<owner>" if "Done exercise" is offered
    Then SmoothLingua work "<owner>" should be completed
    And SmoothLingua work "<owner>" should have perfect result "<perfect>" for "Redo exercise"
    And SmoothLingua activity "SLS2" should have these saved scores for "robin":
      | correct   | total   |
      | <correct> | <total> |
    When I reload the page
    And I open SmoothLingua work "<owner>"
    Then SmoothLingua work "<owner>" should have perfect result "<perfect>" for "Redo exercise"
    When I activate "Redo exercise" in SmoothLingua work "<owner>"
    Then "Done step" should be available in SmoothLingua work "<first>"
    And SmoothLingua work "<owner>" should have no perfect result
    And SmoothLingua has "1" submitted attempts for "robin" in activity "SLS2"

    Examples:
      | owner                  | first                  | first1            | first2            | first3            | first4            | fourth | last                  | last1             | last2             | correct | total | perfect    |
      | aggregate-checked      | aggregate-checked-first | aggregate-left-1 | aggregate-left-2 | aggregate-left-3 | aggregate-left-4 | willow | aggregate-checked-last | aggregate-right-1 | aggregate-right-2 | 5       | 6     | none       |
      | aggregate-checked      | aggregate-checked-first | aggregate-left-1 | aggregate-left-2 | aggregate-left-3 | aggregate-left-4 | cedar  | aggregate-checked-last | aggregate-right-1 | aggregate-right-2 | 6       | 6     | Well done! |
      | aggregate-mixed        | aggregate-mixed-first   | aggregate-check  | aggregate-check  | aggregate-check  | aggregate-check  | cedar  | aggregate-mixed-last   | aggregate-manual  | aggregate-manual  | 1       | 1     | Well done! |
      | aggregate-manual-owner | aggregate-manual-first  | aggregate-note   | aggregate-note   | aggregate-note   | aggregate-note   | cedar  | aggregate-manual-last  | aggregate-detail  | aggregate-detail  | 0       | 0     | none       |
