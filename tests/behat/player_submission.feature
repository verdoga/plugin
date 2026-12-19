@mod_smoothlingua @mod_smoothlingua_submission @javascript
Feature: A learner submits SmoothLingua work through the lesson player

  Background:
    Given the following "courses" exist:
      | fullname          | shortname | format | enablecompletion | showcompletionconditions |
      | Submission course | SUB       | topics | 1                | 1                        |
    And the following "users" exist:
      | username | firstname | lastname |
      | robin    | Robin     | Reed     |
      | teacher  | Morgan    | Moss     |
    And the following "course enrolments" exist:
      | user    | course | role           |
      | robin   | SUB    | student        |
      | teacher | SUB    | editingteacher |

  @b03
  Scenario: A text submission preserves significant characters and the original learner input
    Given the SmoothLingua submission fixture "normalization" is published as "Text checks" in course "SUB"
    And I am on the "SLN1" "activity" page logged in as "robin"
    And I open SmoothLingua work "norm-owner"
    When I enter the SmoothLingua submission input "text_case"
    And I activate "Done" in SmoothLingua work "norm-owner"
    Then SmoothLingua work "norm-owner" should show the score "3 of 7 correct (42.86%)"
    And the SmoothLingua text feedback should match:
      | node         | input | mark      |
      | norm-unicode | 1     | Correct   |
      | norm-punct   | 1     | Correct   |
      | norm-exact   | 1     | Correct   |
      | norm-other   | 1     | Incorrect |
      | norm-accent  | 1     | Incorrect |
      | norm-digit   | 1     | Incorrect |
      | norm-symbol  | 1     | Incorrect |
    And the saved SmoothLingua fields should match submission input "text_case"
    And SmoothLingua work "norm-owner" should be not completed
    When I reload the page
    And I open SmoothLingua work "norm-owner"
    Then the saved SmoothLingua fields should match submission input "text_case"
    And SmoothLingua work "norm-owner" should show the score "3 of 7 correct (42.86%)"
    And SmoothLingua work "norm-owner" should be not completed
    And the SmoothLingua text feedback should match:
      | node         | input | mark      |
      | norm-unicode | 1     | Correct   |
      | norm-punct   | 1     | Correct   |
      | norm-exact   | 1     | Correct   |
      | norm-other   | 1     | Incorrect |
      | norm-accent  | 1     | Incorrect |
      | norm-digit   | 1     | Incorrect |
      | norm-symbol  | 1     | Incorrect |

  @sl_score_a01
  Scenario Outline: A standalone question accepts either authored alternative as one checked unit
    Given the SmoothLingua submission fixture "score-coverage" is published as "Score coverage" in course "SUB"
    And I am on the "Score coverage" "smoothlingua activity" page logged in as "robin"
    And I open SmoothLingua work "alt-question"
    When I enter "<answer>" in input "1" of SmoothLingua node "alt-question"
    And I activate "Done" in SmoothLingua work "alt-question"
    Then SmoothLingua work "alt-question" should show the score "<score>"
    And SmoothLingua work "alt-question" should be <completion>
    And the SmoothLingua text feedback should match:
      | node         | input | value    | mark   |
      | alt-question | 1     | <answer> | <mark> |
    When I reload the page
    And I open SmoothLingua work "alt-question"
    Then SmoothLingua work "alt-question" should show the score "<score>"
    And SmoothLingua work "alt-question" should be <completion>
    And the SmoothLingua text feedback should match:
      | node         | input | value    | mark   |
      | alt-question | 1     | <answer> | <mark> |

    Examples:
      | answer     | score                   | completion    | mark      |
      | CAFÉ noir! | 1 of 1 correct (100.00%) | completed     | Correct   |
      | Thé vert.  | 1 of 1 correct (100.00%) | completed     | Correct   |
      | cafe noir  | 0 of 1 correct (0.00%)   | not completed | Incorrect |

  @b05
  Scenario: Ordinary Done saves a partial score, the original gaps and an independent free answer
    Given the SmoothLingua submission fixture "partial" is published as "Partial work" in course "SUB"
    And I am on the "SLP1" "activity" page logged in as "robin"
    And I open SmoothLingua work "partial-owner"
    And I enter "cedar" in input "1" of SmoothLingua node "partial-1"
    And I enter "cedar" in input "1" of SmoothLingua node "partial-2"
    And I enter "cedar" in input "1" of SmoothLingua node "partial-3"
    And I enter "willow" in input "1" of SmoothLingua node "partial-4"
    And I enter "A note for the field journal" in input "1" of SmoothLingua node "partial-free"
    And the authenticated SmoothLingua document and player data should omit:
      | Partial author explanation |
    When I activate "Done" in SmoothLingua work "partial-owner"
    Then SmoothLingua work "partial-owner" should show the score "3 of 5 correct (60.00%)"
    And SmoothLingua work "partial-owner" should be completed
    And the SmoothLingua text feedback should match:
      | node      | input | value  | mark      |
      | partial-1 | 1     | cedar  | Correct   |
      | partial-2 | 1     | cedar  | Correct   |
      | partial-3 | 1     | cedar  | Correct   |
      | partial-4 | 1     | willow | Incorrect |
      | partial-5 | 1     |        | Missing   |
    And SmoothLingua input "1" of "partial-free" should be read-only with value "A note for the field journal"
    And SmoothLingua node "partial-free" should have no feedback marks
    And I reload the page
    And I open SmoothLingua work "partial-owner"
    And SmoothLingua work "partial-owner" should show the score "3 of 5 correct (60.00%)"
    And SmoothLingua work "partial-owner" should be completed
    And the SmoothLingua text feedback should match:
      | node      | input | value  | mark      |
      | partial-1 | 1     | cedar  | Correct   |
      | partial-2 | 1     | cedar  | Correct   |
      | partial-3 | 1     | cedar  | Correct   |
      | partial-4 | 1     | willow | Incorrect |
      | partial-5 | 1     |        | Missing   |
    And SmoothLingua input "1" of "partial-5" should be read-only with value ""
    And SmoothLingua input "1" of "partial-free" should be read-only with value "A note for the field journal"
    And SmoothLingua node "partial-free" should have no feedback marks
    And I open the SmoothLingua Answers "partial-key"
    And I should see "Partial author explanation"
    And SmoothLingua has "1" submitted attempts for "robin" in activity "SLP1"

  @work_error_focus
  Scenario: Empty keyboard submission announces the error and returns focus to Done
    Given the SmoothLingua submission fixture "partial" is published as "Partial work" in course "SUB"
    And I am on the "SLP1" "activity" page logged in as "robin"
    And I open SmoothLingua work "partial-owner"
    And "Done" should be available in SmoothLingua work "partial-owner"
    And I observe SmoothLingua submission requests
    And I set the focus on the "[data-sl-node-source='partial-owner'] button[data-sl-work-action='submit']" "css_element"
    When I press the enter key
    Then I should see "Enter an answer, choose an option, or place an item before continuing." in the "[data-sl-node-source='partial-owner'] [data-sl-work-feedback]:not([hidden]) [data-sl-work-error]" "css_element"
    And "//*[@data-sl-status][@role='status'][count(//*[@data-sl-status])=1]" "xpath_element" should exist
    And I should see "Enter an answer, choose an option, or place an item before continuing." in the "[data-sl-status][role='status'][aria-live='polite'][aria-atomic='true']" "css_element"
    And the focused element is "[data-sl-node-source='partial-owner'] button[data-sl-work-action='submit']:enabled" "css_element"
    And the browser should have made "1" SmoothLingua submission requests
    And SmoothLingua has "0" submitted attempts for "robin" in activity "SLP1"
    When I enter "cedar" in input "1" of SmoothLingua node "partial-1"
    And I activate "Done" in SmoothLingua work "partial-owner"
    Then SmoothLingua work "partial-owner" should show the score "1 of 5 correct (20.00%)"
    And SmoothLingua has "1" submitted attempts for "robin" in activity "SLP1"

  @b06
  Scenario Outline: A radio submission uses the authored number after a visual reorder
    Given the SmoothLingua submission fixture "choices" is published as "Choice instances" in course "SUB"
    And I am on the "SLC1" "activity" page logged in as "robin"
    And I open SmoothLingua work "single-owner"
    And I reverse the visible radio instances in SmoothLingua node "single-widget"
    And I observe SmoothLingua submission requests
    When I choose option "<first>" for input "1" of SmoothLingua node "single-widget"
    And I choose option "<last>" for input "1" of SmoothLingua node "single-widget"
    Then only original options "<last>" should be selected for input "1" of "single-widget"
    When I activate "Done" in SmoothLingua work "single-owner"
    Then SmoothLingua work "single-owner" should show the score "<score>"
    And SmoothLingua work "single-owner" should be <completion>
    And the SmoothLingua submission should contain choice "<last>" for input "1" of "single-widget"
    And the read-only SmoothLingua choices in "single-widget" should match:
      | input | selected | labels | group  | options       |
      | 1     | <last>   | Leaf   | <mark> | <last> <mark> |
    When I reload the page
    And I open SmoothLingua work "single-owner"
    Then only original options "<last>" should be selected for input "1" of "single-widget"
    And SmoothLingua work "single-owner" should show the score "<score>"
    And SmoothLingua work "single-owner" should be <completion>
    And the read-only SmoothLingua choices in "single-widget" should match:
      | input | selected | labels | group  | options       |
      | 1     | <last>   | Leaf   | <mark> | <last> <mark> |

    Examples:
      | first | last | score                   | completion    | mark      |
      | 2     | 1    | 1 of 1 correct (100.00%) | completed     | Correct   |
      | 1     | 2    | 0 of 1 correct (0.00%)   | not completed | Incorrect |

  @b07
  Scenario Outline: Multiple choice grades the complete set of original instances
    Given the SmoothLingua submission fixture "choices" is published as "Choice instances" in course "SUB"
    And I am on the "SLC1" "activity" page logged in as "robin"
    And I open SmoothLingua work "multiple-owner"
    When I choose original options "<selected>" of SmoothLingua node "multiple-widget"
    And I activate "Done" in SmoothLingua work "multiple-owner"
    Then SmoothLingua work "multiple-owner" should show the score "<score>"
    And SmoothLingua work "multiple-owner" should be <completion>
    And the SmoothLingua multiple choice "multiple-widget" should show "<feedback>"
    And the read-only SmoothLingua choices in "multiple-widget" should match:
      | input | selected   | labels   | group   | options   |
      | 1     | <selected> | <labels> | <group> | <options> |
    When I reload the page
    And I open SmoothLingua work "multiple-owner"
    Then only original options "<selected>" should be selected for input "1" of "multiple-widget"
    And the SmoothLingua multiple choice "multiple-widget" should show "<feedback>"
    And SmoothLingua work "multiple-owner" should show the score "<score>"
    And SmoothLingua work "multiple-owner" should be <completion>
    And the read-only SmoothLingua choices in "multiple-widget" should match:
      | input | selected   | labels   | group   | options   |
      | 1     | <selected> | <labels> | <group> | <options> |

    Examples:
      | selected | score                   | feedback | completion    | labels         | group                                  | options                         |
      | 1,2      | 1 of 1 correct (100.00%) | complete | completed     | Leaf/Stem      | Correct                                | 1 Correct/2 Correct             |
      | 1        | 0 of 1 correct (0.00%)   | missing  | not completed | Leaf           | Incorrect/The selection is incomplete. | 1 Correct                       |
      | 1,2,3    | 0 of 1 correct (0.00%)   | excess   | not completed | Leaf/Stem/Leaf | Incorrect                              | 1 Correct/2 Correct/3 Incorrect |

  @sl_score_a03 @sl_score_a04
  Scenario Outline: An unanswered choice is marked on the group when a free answer is accepted
    Given the SmoothLingua submission fixture "score-coverage" is published as "Score coverage" in course "SUB"
    And I am on the "Score coverage" "smoothlingua activity" page logged in as "robin"
    And I open SmoothLingua work "empty-<kind>-owner"
    When I enter "Field notes" in input "1" of SmoothLingua node "empty-<kind>-note"
    And I activate "Done" in SmoothLingua work "empty-<kind>-owner"
    Then SmoothLingua work "empty-<kind>-owner" should show the score "0 of 1 correct (0.00%)"
    And SmoothLingua work "empty-<kind>-owner" should be not completed
    And SmoothLingua input "1" of "empty-<kind>-note" should be read-only with value "Field notes"
    And SmoothLingua node "empty-<kind>-note" should have no feedback marks
    And the read-only SmoothLingua choices in "empty-<kind>" should match:
      | input | selected | labels | group   | options |
      | 1     |          |        | <group> |         |
    When I reload the page
    And I open SmoothLingua work "empty-<kind>-owner"
    Then SmoothLingua work "empty-<kind>-owner" should show the score "0 of 1 correct (0.00%)"
    And SmoothLingua work "empty-<kind>-owner" should be not completed
    And SmoothLingua input "1" of "empty-<kind>-note" should be read-only with value "Field notes"
    And SmoothLingua node "empty-<kind>-note" should have no feedback marks
    And the read-only SmoothLingua choices in "empty-<kind>" should match:
      | input | selected | labels | group   | options |
      | 1     |          |        | <group> |         |

    Examples:
      | kind     | group                                |
      | single   | Missing                              |
      | multiple | Missing/The selection is incomplete. |

  @b08
  Scenario: Matching groups can select the same authored option independently
    Given the SmoothLingua submission fixture "choices" is published as "Choice instances" in course "SUB"
    And I am on the "SLC1" "activity" page logged in as "robin"
    And I open SmoothLingua work "matching-owner"
    And I observe SmoothLingua submission requests
    When I choose option "1" for input "1" of SmoothLingua node "matching-widget"
    And I choose option "2" for input "2" of SmoothLingua node "matching-widget"
    And I choose option "1" for input "2" of SmoothLingua node "matching-widget"
    Then only original options "1" should be selected for input "1" of "matching-widget"
    And only original options "1" should be selected for input "2" of "matching-widget"
    When I activate "Done" in SmoothLingua work "matching-owner"
    Then SmoothLingua work "matching-owner" should show the score "2 of 3 correct (66.67%)"
    And SmoothLingua work "matching-owner" should be completed
    And the SmoothLingua submission should contain choice "1" for input "1" of "matching-widget"
    And the SmoothLingua submission should contain choice "1" for input "2" of "matching-widget"
    And the SmoothLingua group feedback in "matching-widget" should match:
      | input | choice | mark    |
      | 1     | 1      | Correct |
      | 2     | 1      | Correct |
      | 3     |        | Missing |
    And the read-only SmoothLingua choices in "matching-widget" should match:
      | input | selected | labels | group   | options   |
      | 1     | 1        | Shared | Correct | 1 Correct |
      | 2     | 1        | Shared | Correct | 1 Correct |
      | 3     |          |        | Missing |           |
    When I reload the page
    And I open SmoothLingua work "matching-owner"
    Then SmoothLingua work "matching-owner" should show the score "2 of 3 correct (66.67%)"
    And SmoothLingua work "matching-owner" should be completed
    And the read-only SmoothLingua choices in "matching-widget" should match:
      | input | selected | labels | group   | options   |
      | 1     | 1        | Shared | Correct | 1 Correct |
      | 2     | 1        | Shared | Correct | 1 Correct |
      | 3     |          |        | Missing |           |

  @sl_score_a05
  Scenario: Matching keeps incorrect and missing pairs distinct at their original addresses
    Given the SmoothLingua submission fixture "choices" is published as "Choice instances" in course "SUB"
    And I am on the "SLC1" "activity" page logged in as "robin"
    And I open SmoothLingua work "matching-owner"
    When I choose option "2" for input "1" of SmoothLingua node "matching-widget"
    And I choose option "1" for input "2" of SmoothLingua node "matching-widget"
    And I activate "Done" in SmoothLingua work "matching-owner"
    Then SmoothLingua work "matching-owner" should show the score "1 of 3 correct (33.33%)"
    And SmoothLingua work "matching-owner" should be not completed
    And the read-only SmoothLingua choices in "matching-widget" should match:
      | input | selected | labels    | group   | options     |
      | 1     | 2        | Alternate | Incorrect | 2 Incorrect |
      | 2     | 1        | Shared    | Correct   | 1 Correct   |
      | 3     |          |           | Missing |             |
    When I reload the page
    And I open SmoothLingua work "matching-owner"
    Then SmoothLingua work "matching-owner" should show the score "1 of 3 correct (33.33%)"
    And SmoothLingua work "matching-owner" should be not completed
    And the read-only SmoothLingua choices in "matching-widget" should match:
      | input | selected | labels    | group   | options     |
      | 1     | 2        | Alternate | Incorrect | 2 Incorrect |
      | 2     | 1        | Shared    | Correct   | 1 Correct   |
      | 3     |          |           | Missing |             |

  @b09
  Scenario Outline: Numbered ordering credits interchangeable instances and retains empty positions
    Given the SmoothLingua submission fixture "ordering" is published as "Ordering instances" in course "SUB"
    And I am on the "SLO1" "activity" page logged in as "robin"
    And I open SmoothLingua work "numbered-owner"
    When I exercise the numbered SmoothLingua ordering controls in "numbered-widget"
    And I place original SmoothLingua items "<placements>" in "numbered-widget"
    And I activate "Done" in SmoothLingua work "numbered-owner"
    Then SmoothLingua work "numbered-owner" should show the score "<score>"
    And the SmoothLingua ordering "numbered-widget" should show "<layout>"
    And the SmoothLingua numbered feedback in "numbered-widget" should show "<feedback>"
    And SmoothLingua work "numbered-owner" should be <completion>
    When I reload the page
    And I open SmoothLingua work "numbered-owner"
    Then the SmoothLingua ordering "numbered-widget" should show "<layout>"
    And the SmoothLingua numbered feedback in "numbered-widget" should show "<feedback>"
    And SmoothLingua work "numbered-owner" should show the score "<score>"
    And SmoothLingua work "numbered-owner" should be <completion>

    Examples:
      | placements | score                   | layout | feedback | completion    |
      | 1:1,2:2    | 2 of 2 correct (100.00%) | 1/2    | full     | completed     |
      | 1:1        | 1 of 2 correct (50.00%)  | 1/-    | partial  | not completed |

  @b10
  Scenario: Reversing the stored order within one named group keeps its full score
    Given the SmoothLingua submission fixture "ordering" is published as "Ordering instances" in course "SUB"
    And I am on the "SLO1" "activity" page logged in as "robin"
    And I open SmoothLingua work "named-owner"
    When I place original SmoothLingua items "1:1,2:1" in "named-widget"
    And I activate "Done" in SmoothLingua work "named-owner"
    Then SmoothLingua work "named-owner" should show the score "2 of 2 correct (100.00%)"
    And the SmoothLingua ordering "named-widget" should show "1,2/-"
    And SmoothLingua work "named-owner" should be completed
    When I reload the page
    And I open SmoothLingua work "named-owner"
    Then the SmoothLingua ordering "named-widget" should show "1,2/-"
    And SmoothLingua work "named-owner" should show the score "2 of 2 correct (100.00%)"
    When I activate "Redo" in SmoothLingua work "named-owner"
    And I place original SmoothLingua items "2:1,1:1" in "named-widget"
    And I activate "Done" in SmoothLingua work "named-owner"
    Then SmoothLingua work "named-owner" should show the score "2 of 2 correct (100.00%)"
    And the SmoothLingua ordering "named-widget" should show "2,1/-"
    When I reload the page
    And I open SmoothLingua work "named-owner"
    Then the SmoothLingua ordering "named-widget" should show "2,1/-"
    And SmoothLingua work "named-owner" should show the score "2 of 2 correct (100.00%)"
    And SmoothLingua work "named-owner" should be completed
    And SmoothLingua has "2" submitted attempts for "robin" in activity "SLO1"

  @sl_score_a06
  Scenario: Numbered ordering distinguishes correct, incorrect and unplaced originals
    Given the SmoothLingua submission fixture "score-coverage" is published as "Score coverage" in course "SUB"
    And I am on the "Score coverage" "smoothlingua activity" page logged in as "robin"
    And I open SmoothLingua work "distinct-numbered-owner"
    When I place original SmoothLingua items "1:1,2:3" in "distinct-numbered"
    And I activate "Done" in SmoothLingua work "distinct-numbered-owner"
    Then SmoothLingua work "distinct-numbered-owner" should show the score "1 of 3 correct (33.33%)"
    And SmoothLingua work "distinct-numbered-owner" should be not completed
    And the SmoothLingua ordering "distinct-numbered" should show "1/-/2"
    And the read-only SmoothLingua ordering in "distinct-numbered" should have these addresses:
      | address    | label      | placement | mark      |
      | item 1     | Cedar      | 1         | Correct   |
      | item 2     | Birch      | 3         | Incorrect |
      | item 3     | Willow     | bank      | Missing   |
      | position 1 | Position 1 |           |           |
      | position 2 | Position 2 |           | Missing   |
      | position 3 | Position 3 |           |           |
    When I reload the page
    And I open SmoothLingua work "distinct-numbered-owner"
    Then SmoothLingua work "distinct-numbered-owner" should show the score "1 of 3 correct (33.33%)"
    And SmoothLingua work "distinct-numbered-owner" should be not completed
    And the SmoothLingua ordering "distinct-numbered" should show "1/-/2"
    And the read-only SmoothLingua ordering in "distinct-numbered" should have these addresses:
      | address    | label      | placement | mark      |
      | item 1     | Cedar      | 1         | Correct   |
      | item 2     | Birch      | 3         | Incorrect |
      | item 3     | Willow     | bank      | Missing   |
      | position 1 | Position 1 |           |           |
      | position 2 | Position 2 |           | Missing   |
      | position 3 | Position 3 |           |           |

  @sl_score_a07
  Scenario: Named ordering distinguishes correct, incorrect and unplaced originals
    Given the SmoothLingua submission fixture "score-coverage" is published as "Score coverage" in course "SUB"
    And I am on the "Score coverage" "smoothlingua activity" page logged in as "robin"
    And I open SmoothLingua work "distinct-named-owner"
    When I place original SmoothLingua items "1:1,2:1" in "distinct-named"
    And I activate "Done" in SmoothLingua work "distinct-named-owner"
    Then SmoothLingua work "distinct-named-owner" should show the score "1 of 3 correct (33.33%)"
    And SmoothLingua work "distinct-named-owner" should be not completed
    And the SmoothLingua ordering "distinct-named" should show "1,2/-"
    And the read-only SmoothLingua ordering in "distinct-named" should have these addresses:
      | address    | label      | placement | mark      |
      | item 1     | Cedar      | 1         | Correct   |
      | item 2     | Birch      | 1         | Incorrect |
      | item 3     | Willow     | bank      | Missing   |
      | position 1 | Grove      |           |           |
      | position 2 | Brook      |           |           |
    When I reload the page
    And I open SmoothLingua work "distinct-named-owner"
    Then SmoothLingua work "distinct-named-owner" should show the score "1 of 3 correct (33.33%)"
    And SmoothLingua work "distinct-named-owner" should be not completed
    And the SmoothLingua ordering "distinct-named" should show "1,2/-"
    And the read-only SmoothLingua ordering in "distinct-named" should have these addresses:
      | address    | label      | placement | mark      |
      | item 1     | Cedar      | 1         | Correct   |
      | item 2     | Birch      | 1         | Incorrect |
      | item 3     | Willow     | bank      | Missing   |
      | position 1 | Grove      |           |           |
      | position 2 | Brook      |           |           |

  @sl_score_a08
  Scenario: Free text, choices, matching and both ordering modes save input without checked units
    Given the SmoothLingua submission fixture "score-coverage" is published as "Score coverage" in course "SUB"
    And I am on the "Score coverage" "smoothlingua activity" page logged in as "robin"
    And I choose the Moodle plain text editor in my user preferences
    And I open "Score coverage" with the SmoothLingua page query "pageid=main"
    And I open SmoothLingua work "free-controls-owner"
    When I enter "An unchecked phrase" in input "1" of SmoothLingua node "free-question"
    And I enter "An unchecked draft" in input "1" of SmoothLingua node "free-textarea"
    And I choose option "2" for input "1" of SmoothLingua node "free-single"
    And I choose original options "2,3" of SmoothLingua node "free-multiple"
    And I choose option "2" for input "1" of SmoothLingua node "free-matching"
    And I choose option "1" for input "3" of SmoothLingua node "free-matching"
    And I place original SmoothLingua items "1:3" in "free-numbered"
    And I place original SmoothLingua items "2:1,3:1" in "free-named"
    And I activate "Done" in SmoothLingua work "free-controls-owner"
    Then SmoothLingua work "free-controls-owner" should have no score
    And SmoothLingua work "free-controls-owner" should be completed
    And SmoothLingua input "1" of "free-question" should be read-only with value "An unchecked phrase"
    And SmoothLingua node "free-question" should have no feedback marks
    And SmoothLingua input "1" of "free-textarea" should be read-only with value "An unchecked draft"
    And SmoothLingua node "free-textarea" should have no feedback marks
    And the read-only SmoothLingua choices in "free-single" should match:
      | input | selected | labels | group | options |
      | 1     | 2        | Leaf   |       |         |
    And the read-only SmoothLingua choices in "free-multiple" should match:
      | input | selected | labels    | group | options |
      | 1     | 2,3      | Stem/Leaf |       |         |
    And the read-only SmoothLingua choices in "free-matching" should match:
      | input | selected | labels    | group | options |
      | 1     | 2        | Alternate |       |         |
      | 2     |          |           |       |         |
      | 3     | 1        | Shared    |       |         |
    And the SmoothLingua ordering "free-numbered" should show "-/-/1"
    And the read-only SmoothLingua ordering in "free-numbered" should have these addresses:
      | address    | label      | placement | mark |
      | item 1     | Cedar      | 3         |      |
      | item 2     | Birch      | bank      |      |
      | item 3     | Willow     | bank      |      |
      | position 1 | Position 1 |           |      |
      | position 2 | Position 2 |           |      |
      | position 3 | Position 3 |           |      |
    And the SmoothLingua ordering "free-named" should show "2,3/-"
    And the read-only SmoothLingua ordering in "free-named" should have these addresses:
      | address    | label      | placement | mark |
      | item 1     | Cedar      | bank      |      |
      | item 2     | Birch      | 1         |      |
      | item 3     | Willow     | 1         |      |
      | position 1 | Grove      |           |      |
      | position 2 | Brook      |           |      |
    And SmoothLingua activity "Score coverage" should have these saved scores for "robin":
      | correct | total |
      | 0       | 0     |
    When I reload the page
    And I open SmoothLingua work "free-controls-owner"
    Then SmoothLingua work "free-controls-owner" should have no score
    And SmoothLingua work "free-controls-owner" should be completed
    And SmoothLingua input "1" of "free-question" should be read-only with value "An unchecked phrase"
    And SmoothLingua node "free-question" should have no feedback marks
    And SmoothLingua input "1" of "free-textarea" should be read-only with value "An unchecked draft"
    And SmoothLingua node "free-textarea" should have no feedback marks
    And the read-only SmoothLingua choices in "free-single" should match:
      | input | selected | labels | group | options |
      | 1     | 2        | Leaf   |       |         |
    And the read-only SmoothLingua choices in "free-multiple" should match:
      | input | selected | labels    | group | options |
      | 1     | 2,3      | Stem/Leaf |       |         |
    And the read-only SmoothLingua choices in "free-matching" should match:
      | input | selected | labels    | group | options |
      | 1     | 2        | Alternate |       |         |
      | 2     |          |           |       |         |
      | 3     | 1        | Shared    |       |         |
    And the SmoothLingua ordering "free-numbered" should show "-/-/1"
    And the read-only SmoothLingua ordering in "free-numbered" should have these addresses:
      | address    | label      | placement | mark |
      | item 1     | Cedar      | 3         |      |
      | item 2     | Birch      | bank      |      |
      | item 3     | Willow     | bank      |      |
      | position 1 | Position 1 |           |      |
      | position 2 | Position 2 |           |      |
      | position 3 | Position 3 |           |      |
    And the SmoothLingua ordering "free-named" should show "2,3/-"
    And the read-only SmoothLingua ordering in "free-named" should have these addresses:
      | address    | label      | placement | mark |
      | item 1     | Cedar      | bank      |      |
      | item 2     | Birch      | 1         |      |
      | item 3     | Willow     | 1         |      |
      | position 1 | Grove      |           |      |
      | position 2 | Brook      |           |      |

  @sl_score_a08 @sl_score_r1
  Scenario: Redo restores the exact authored standalone textarea after an accepted empty response
    Given the SmoothLingua submission fixture "score-coverage" is published as "Score coverage" in course "SUB"
    And I am on the "Score coverage" "smoothlingua activity" page logged in as "robin"
    And I choose the Moodle plain text editor in my user preferences
    And I open "Score coverage" with the SmoothLingua page query "pageid=main"
    And I open SmoothLingua work "standalone-textarea"
    And the SmoothLingua textarea in "standalone-textarea" should be editable with exact text:
      """
      First line

      Last line

      """
    When I enter "" in input "1" of SmoothLingua node "standalone-textarea"
    And I activate "Done" in SmoothLingua work "standalone-textarea"
    Then SmoothLingua input "1" of "standalone-textarea" should be read-only with value ""
    And SmoothLingua work "standalone-textarea" should have no score
    And SmoothLingua node "standalone-textarea" should have no feedback marks
    And SmoothLingua work "standalone-textarea" should have no perfect result
    And SmoothLingua work "standalone-textarea" should be completed
    And SmoothLingua has "1" submitted attempts for "robin" in activity "Score coverage"
    And SmoothLingua activity "Score coverage" should have these saved scores for "robin":
      | correct | total |
      | NULL    | NULL  |
    When I reload the page
    And I open SmoothLingua work "standalone-textarea"
    Then SmoothLingua input "1" of "standalone-textarea" should be read-only with value ""
    And SmoothLingua work "standalone-textarea" should have no score
    And SmoothLingua node "standalone-textarea" should have no feedback marks
    And SmoothLingua work "standalone-textarea" should have no perfect result
    And SmoothLingua work "standalone-textarea" should be completed
    When I activate "Redo" in SmoothLingua work "standalone-textarea"
    Then "Done" should be available in SmoothLingua work "standalone-textarea"
    And the SmoothLingua textarea in "standalone-textarea" should be editable with exact text:
      """
      First line

      Last line

      """
    And SmoothLingua work "standalone-textarea" should have no score
    And SmoothLingua node "standalone-textarea" should have no feedback marks
    And SmoothLingua work "standalone-textarea" should have no perfect result
    And SmoothLingua work "standalone-textarea" should be completed
    And SmoothLingua has "1" submitted attempts for "robin" in activity "Score coverage"
    And SmoothLingua activity "Score coverage" should have these saved scores for "robin":
      | correct | total |
      | NULL    | NULL  |
    When I reload the page
    And I open SmoothLingua work "standalone-textarea"
    Then SmoothLingua input "1" of "standalone-textarea" should be read-only with value ""

  @b13
  Scenario Outline: A definition error is local and preserves the unsaved value
    Given the SmoothLingua submission fixture "errors" is published as "Definition errors" in course "SUB"
    And I am on the "SLE1" "activity" page logged in as "robin"
    And I open SmoothLingua work "valid-owner"
    And I enter "cedar" in input "1" of SmoothLingua node "valid-question"
    And I activate "Done" in SmoothLingua work "valid-owner"
    And SmoothLingua work "valid-owner" should show the score "1 of 1 correct (100.00%)"
    When I open SmoothLingua work "<owner>"
    And I enter the SmoothLingua erroneous definition input "<node>"
    And I activate "Done" in SmoothLingua work "<owner>"
    Then SmoothLingua work "<owner>" should show the submission feedback "lessonerror"
    And the SmoothLingua erroneous definition input "<node>" should remain in the form
    And SmoothLingua work "valid-owner" should be completed
    And SmoothLingua has "1" submitted attempts for "robin" in activity "SLE1"

    Examples:
      | owner              | node         |
      | bad-question-owner | bad-question |
      | bad-matching-owner | bad-matching |

  @b14
  Scenario: Revised keys apply to a new attempt while the saved score belongs to the old publication
    Given the SmoothLingua submission fixture "revision-before" is published as "Revision work" in course "SUB"
    And I am on the "SLR1" "activity" page logged in as "robin"
    And I open SmoothLingua work "revision-owner"
    And I enter "cedar" in input "1" of SmoothLingua node "revision-question"
    And I activate "Done" in SmoothLingua work "revision-owner"
    And SmoothLingua work "revision-owner" should show the score "1 of 1 correct (100.00%)"
    And I activate "Redo" in SmoothLingua work "revision-owner"
    And I enter "cedar" in input "1" of SmoothLingua node "revision-question"
    When the SmoothLingua submission fixture "revision-after" is published as "Revision work" in course "SUB"
    And I activate "Done" in SmoothLingua work "revision-owner"
    Then SmoothLingua work "revision-owner" should offer the current lesson
    And SmoothLingua has "1" submitted attempts for "robin" in activity "SLR1"
    When I follow the current SmoothLingua lesson from work "revision-owner"
    And I open SmoothLingua work "revision-owner"
    Then SmoothLingua saved input "1" of "revision-question" should show "cedar" with mark "Correct"
    And SmoothLingua input "1" of "revision-question" should be read-only with value ""
    And SmoothLingua work "revision-owner" should show the score "1 of 1 correct (100.00%)"
    When I activate "Redo" in SmoothLingua work "revision-owner"
    And I enter "cedar" in input "1" of SmoothLingua node "revision-question"
    And I activate "Done" in SmoothLingua work "revision-owner"
    Then SmoothLingua work "revision-owner" should show the score "0 of 1 correct (0.00%)"
    And SmoothLingua work "revision-owner" should be not completed
    And the SmoothLingua text feedback should match:
      | node              | input | value | mark      |
      | revision-question | 1     | cedar | Incorrect |
    When I reload the page
    And I open SmoothLingua work "revision-owner"
    Then SmoothLingua work "revision-owner" should show the score "0 of 1 correct (0.00%)"
    And SmoothLingua work "revision-owner" should be not completed
    And the SmoothLingua text feedback should match:
      | node              | input | value | mark      |
      | revision-question | 1     | cedar | Incorrect |
    And SmoothLingua activity "SLR1" should have these saved scores for "robin":
      | correct | total |
      | 1       | 1     |
      | 0       | 1     |

  @b16
  Scenario: Ordinary re-submission changes the page progress and the Moodle activity completion report
    Given the SmoothLingua submission fixture "threshold" is published as "Threshold practice" in course "SUB"
    And SmoothLingua activity "SLT1" uses automatic completion for "all tasks"
    And I am on the "Submission course" course page logged in as "robin"
    And I follow "Threshold practice"
    And I open SmoothLingua work "threshold-owner"
    When I enter "cedar" in input "1" of SmoothLingua node "threshold-1"
    And I enter "cedar" in input "1" of SmoothLingua node "threshold-2"
    And I activate "Done" in SmoothLingua work "threshold-owner"
    Then SmoothLingua work "threshold-owner" should show the score "2 of 4 correct (50.00%)"
    And SmoothLingua work "threshold-owner" should be not completed
    And the SmoothLingua text feedback should match:
      | node        | input | value | mark    |
      | threshold-1 | 1     | cedar | Correct |
      | threshold-2 | 1     | cedar | Correct |
      | threshold-3 | 1     |       | Missing |
      | threshold-4 | 1     |       | Missing |
    And I open the SmoothLingua Answers "threshold-key"
    And I should see "Threshold author key"
    And SmoothLingua has "1" submitted attempts for "robin" in activity "SLT1"
    When I reload the page
    And I open SmoothLingua work "threshold-owner"
    Then SmoothLingua work "threshold-owner" should show the score "2 of 4 correct (50.00%)"
    And SmoothLingua work "threshold-owner" should be not completed
    And the SmoothLingua text feedback should match:
      | node        | input | value | mark    |
      | threshold-1 | 1     | cedar | Correct |
      | threshold-2 | 1     | cedar | Correct |
      | threshold-3 | 1     |       | Missing |
      | threshold-4 | 1     |       | Missing |
    And I open the SmoothLingua Answers "threshold-key"
    And I should see "Threshold author key"
    When I activate "Redo" in SmoothLingua work "threshold-owner"
    Then SmoothLingua input "1" of "threshold-1" should be editable with value ""
    And SmoothLingua node "threshold-1" should have no feedback marks
    And SmoothLingua node "threshold-3" should have no feedback marks
    And SmoothLingua node "threshold-key" should be hidden
    When I enter "cedar" in input "1" of SmoothLingua node "threshold-1"
    And I enter "cedar" in input "1" of SmoothLingua node "threshold-2"
    And I enter "cedar" in input "1" of SmoothLingua node "threshold-3"
    And I enter "cedar" in input "1" of SmoothLingua node "threshold-4"
    And I activate "Done" in SmoothLingua work "threshold-owner"
    Then SmoothLingua work "threshold-owner" should show the score "4 of 4 correct (100.00%)"
    And SmoothLingua work "threshold-owner" should be completed
    And I open the SmoothLingua settings drawer
    And I should see "1 of 1" in the "[data-sl-statistics]" "css_element"
    And I log out
    And I am on the "Submission course" course page logged in as "teacher"
    And "Robin Reed" user has completed "Threshold practice" activity
    And I log out
    And I am on the "SLT1" "activity" page logged in as "robin"
    And I open SmoothLingua work "threshold-owner"
    When I activate "Redo" in SmoothLingua work "threshold-owner"
    Then "Done" should be available in SmoothLingua work "threshold-owner"
    And SmoothLingua work "threshold-owner" should be completed
    And the authenticated SmoothLingua document and player data should omit:
      | Threshold author key |
    When I reload the page
    And I open SmoothLingua work "threshold-owner"
    Then SmoothLingua work "threshold-owner" should show the score "4 of 4 correct (100.00%)"
    When I activate "Redo" in SmoothLingua work "threshold-owner"
    And I enter "cedar" in input "1" of SmoothLingua node "threshold-1"
    And I activate "Done" in SmoothLingua work "threshold-owner"
    Then SmoothLingua work "threshold-owner" should show the score "1 of 4 correct (25.00%)"
    And SmoothLingua work "threshold-owner" should be not completed
    And I open the SmoothLingua Answers "threshold-key"
    And I should see "Threshold author key"
    And I open the SmoothLingua settings drawer
    And I should see "0 of 1" in the "[data-sl-statistics]" "css_element"
    And SmoothLingua has "3" submitted attempts for "robin" in activity "SLT1"
    When I reload the page
    And I open SmoothLingua work "threshold-owner"
    Then SmoothLingua work "threshold-owner" should show the score "1 of 4 correct (25.00%)"
    And SmoothLingua work "threshold-owner" should be not completed
    And SmoothLingua input "1" of "threshold-1" should be read-only with value "cedar"
    And SmoothLingua input "1" of "threshold-2" should be read-only with value ""
    When I log out
    And I am on the "Submission course" course page logged in as "teacher"
    Then "Robin Reed" user has not completed "Threshold practice" activity

  @b28
  Scenario Outline: A retry after a broken exchange confirms exactly one new attempt
    Given the SmoothLingua submission fixture "retry" is published as "Retry practice" in course "SUB"
    And I am on the "SLI1" "activity" page logged in as "robin"
    And I open SmoothLingua work "retry-owner"
    And I enter "cedar" in input "1" of SmoothLingua node "retry-value"
    And I activate "Done" in SmoothLingua work "retry-owner"
    And SmoothLingua work "retry-owner" should show the score "1 of 1 correct (100.00%)"
    And I activate "Redo" in SmoothLingua work "retry-owner"
    And I enter "willow" in input "1" of SmoothLingua node "retry-value"
    And I interrupt the next SmoothLingua submission "<failure>"
    When I activate "Done" in SmoothLingua work "retry-owner"
    Then SmoothLingua work "retry-owner" should hold a single busy submission
    And SmoothLingua has "<before>" submitted attempts for "robin" in activity "SLI1"
    When I release the interrupted SmoothLingua submission
    Then SmoothLingua work "retry-owner" should offer a submission retry
    And SmoothLingua input "1" of "retry-value" should be editable with value "willow"
    And SmoothLingua work "retry-owner" should be completed
    When I retry the SmoothLingua submission in "retry-owner"
    Then SmoothLingua work "retry-owner" should show the score "0 of 1 correct (0.00%)"
    And the SmoothLingua submission should have retried exactly the original request body
    When I reload the page
    And I open SmoothLingua work "retry-owner"
    Then SmoothLingua work "retry-owner" should show the score "0 of 1 correct (0.00%)"
    And SmoothLingua input "1" of "retry-value" should be read-only with value "willow"
    And SmoothLingua has "2" submitted attempts for "robin" in activity "SLI1"

    Examples:
      | failure         | before |
      | before delivery | 1      |
      | after commit    | 2      |

  @b32
  Scenario Outline: Viewing theory follows the Moodle completion setting without making a learning attempt
    Given the SmoothLingua submission fixture "theory" is published as "Theory" in course "SUB"
    And the following "activities" exist:
      | activity | name            | course | completion |
      | page     | Reading marker  | SUB    | 1          |
    And SmoothLingua activity "SLV1" uses automatic completion for "<rule>"
    When I am on the "Submission course" course page logged in as "robin"
    And I follow "Theory"
    Then I should see "A cedar is a tree."
    And SmoothLingua has "0" submitted attempts for "robin" in activity "SLV1"
    When I log out
    And I am on the "Submission course" course page logged in as "teacher"
    And I go to the current course activity completion report
    Then the stock Moodle completion report should show "Theory" for "Robin Reed" as "<status>"

    Examples:
      | rule | status    |
      | none | untracked |
      | view | completed |

  @b29 @sl_s07
  Scenario: An older form cannot replace a submission from a separate session for the same learner
    Given the SmoothLingua submission fixture "retry" is published as "Retry practice" in course "SUB"
    And I am on the "SLI1" "activity" page logged in as "robin"
    And I open SmoothLingua work "retry-owner"
    And I enter "cedar" in input "1" of SmoothLingua node "retry-value"
    And I open the same SmoothLingua activity in a separate Moodle session for "robin"
    And I open SmoothLingua work "retry-owner"
    And I enter "willow" in input "1" of SmoothLingua node "retry-value"
    When I return to the "first" SmoothLingua learner session
    And I interrupt the next SmoothLingua submission "after commit"
    And I activate "Done" in SmoothLingua work "retry-owner"
    Then SmoothLingua work "retry-owner" should hold a single busy submission
    And SmoothLingua work "retry-owner" should have no perfect result
    And SmoothLingua has "1" submitted attempts for "robin" in activity "SLI1"
    When I release the interrupted SmoothLingua submission
    And I retry the SmoothLingua submission in "retry-owner"
    Then SmoothLingua work "retry-owner" should show the score "1 of 1 correct (100.00%)"
    And the SmoothLingua submission should have retried exactly the original request body
    And SmoothLingua work "retry-owner" should show exactly one perfect result "Well done!" beside "Redo"
    When I return to the "second" SmoothLingua learner session
    And I activate "Done" in SmoothLingua work "retry-owner"
    Then SmoothLingua work "retry-owner" should offer the current lesson
    And SmoothLingua has "1" submitted attempts for "robin" in activity "SLI1"
    When I follow the current SmoothLingua lesson from work "retry-owner"
    And I open SmoothLingua work "retry-owner"
    Then SmoothLingua input "1" of "retry-value" should be read-only with value "cedar"
    When I return to the "first" SmoothLingua learner session
    And I reload the page
    And I open SmoothLingua work "retry-owner"
    Then SmoothLingua work "retry-owner" should show the score "1 of 1 correct (100.00%)"
    And SmoothLingua input "1" of "retry-value" should be read-only with value "cedar"
    And SmoothLingua work "retry-owner" should show exactly one perfect result "Well done!" beside "Redo"

  @b38
  Scenario: A saved 5001 out of 10000 score is formatted as 50.01 percent
    Given the SmoothLingua submission fixture "retry" is published as "Retry practice" in course "SUB"
    And SmoothLingua activity "SLI1" has a historical score "5001" of "10000" for "robin"
    When I am on the "SLI1" "activity" page logged in as "robin"
    And I open SmoothLingua work "retry-owner"
    Then SmoothLingua work "retry-owner" should show the score "5001 of 10000 correct (50.01%)"
    And SmoothLingua work "retry-owner" should be completed
    And "Redo" should be available in SmoothLingua work "retry-owner"

  @sl_s01
  Scenario Outline: Choice marks keep their three addresses and one native heading per group after real work
    Given the test user "robin" has Moodle profile language "<lang>"
    And the SmoothLingua submission fixture "fieldwork" is published as "Fieldwork" in course "SUB"
    And I log in as "robin"
    And I save my SmoothLingua profile navigation as "<mode>" through Moodle preferences
    And I open "Fieldwork" with the SmoothLingua page query "pageid=main"
    And the SmoothLingua document language should be "<lang>"
    And I open SmoothLingua work "choice-owner"
    When I choose option "1" for input "1" of SmoothLingua node "choice-match"
    And I choose option "2" for input "2" of SmoothLingua node "choice-match"
    And I choose original options "1,2,3" of SmoothLingua node "choice-multiple"
    And I activate "<done>" in SmoothLingua work "choice-owner"
    Then SmoothLingua work "choice-owner" should show the score "<initial>"
    And SmoothLingua choice headings in "choice-match" should have these marks:
      | mark        |
      | <correct>   |
      | <incorrect> |
      | <missing>   |
    And SmoothLingua choice headings in "choice-single" should have these marks:
      | mark      |
      | <missing> |
    And SmoothLingua choice headings in "choice-multiple" should have these marks:
      | mark        |
      | <incorrect> |
    And SmoothLingua work "choice-owner" should have no perfect result
    When I reload the page
    And I open SmoothLingua work "choice-owner"
    Then SmoothLingua work "choice-owner" should show the score "<initial>"
    When I activate "<redo>" in SmoothLingua work "choice-owner"
    Then "<done>" should be available in SmoothLingua work "choice-owner"
    And SmoothLingua node "choice-match" should have no feedback marks
    And SmoothLingua node "choice-single" should have no feedback marks
    And SmoothLingua node "choice-multiple" should have no feedback marks
    When I choose option "1" for input "1" of SmoothLingua node "choice-match"
    And I choose option "1" for input "2" of SmoothLingua node "choice-match"
    And I choose option "2" for input "3" of SmoothLingua node "choice-match"
    And I choose option "1" for input "1" of SmoothLingua node "choice-single"
    And I choose original options "1,2" of SmoothLingua node "choice-multiple"
    And I activate "<done>" in SmoothLingua work "choice-owner"
    Then SmoothLingua work "choice-owner" should show the score "<final>"
    And SmoothLingua work "choice-owner" should show exactly one perfect result "<perfect>" beside "<redo>"
    And SmoothLingua activity "SLOA1" should have these saved scores for "robin":
      | correct | total |
      | 1       | 5     |
      | 5       | 5     |

    Examples:
      | mode     | lang | done   | redo             | correct | incorrect | missing | initial                | final                    | perfect    |
      | contents | en   | Done   | Redo             | Correct | Incorrect | Missing | 1 of 5 correct (20.00%) | 5 of 5 correct (100.00%) | Well done! |
      | panel    | ru   | Готово | Выполнить заново | Верно   | Неверно   | Отсутствует | Верно: 1 из 5 (20,00%)   | Верно: 5 из 5 (100,00%)   | Отлично!   |

  @sl_s02
  Scenario Outline: Each ordering result is printed once in its numbered heading and contributes to the owner
    Given the test user "robin" has Moodle profile language "<lang>"
    And the SmoothLingua submission fixture "fieldwork" is published as "Fieldwork" in course "SUB"
    And I am on the "SLOA1" "activity" page logged in as "robin"
    And I open SmoothLingua work "ordering-owner"
    Then the SmoothLingua document language should be "<lang>"
    And SmoothLingua ordering heading "position-one" should be "<task> 1 — Field &#65; & <b>" and no separate score
    And SmoothLingua ordering heading "group-two" should be "<task> 2" and no separate score
    And SmoothLingua ordering heading "position-three" should be "<task> 3" and no separate score
    And SmoothLingua ordering heading "group-four" should be "<task> 4" and no separate score
    And I open SmoothLingua work "ordering-second"
    And SmoothLingua ordering heading "position-first-again" should be "<task> 1" and no separate score
    And the standalone SmoothLingua ordering "position-alone" should have the H4 title "<standalone>"
    When I arrange these SmoothLingua ordering widgets:
      | node           | positions             |
      | position-one   | 1:1,2:2,3:3,4:4,5:5  |
      | group-two      | <two>                 |
      | position-three | <three>               |
      | group-four     | <four>                |
    And I activate "<done>" in SmoothLingua work "ordering-owner"
    Then SmoothLingua work "ordering-owner" should show the score "<score>"
    And SmoothLingua work "ordering-owner" should be <completion>
    And SmoothLingua ordering heading "position-one" should be "<task> 1 — Field &#65; & <b> — <one_score>" and no separate score
    And SmoothLingua ordering heading "group-two" should be "<task> 2 — <two_score>" and no separate score
    And SmoothLingua ordering heading "position-three" should be "<task> 3 — <three_score>" and no separate score
    And SmoothLingua ordering heading "group-four" should be "<task> 4 — <four_score>" and no separate score
    And SmoothLingua activity "SLOA1" should have these saved scores for "robin":
      | correct   | total |
      | <correct> | 20    |
    When I reload the page
    And I open SmoothLingua work "ordering-owner"
    Then SmoothLingua work "ordering-owner" should show the score "<score>"
    And SmoothLingua ordering heading "group-four" should be "<task> 4 — <four_score>" and no separate score
    When I activate "<redo>" in SmoothLingua work "ordering-owner"
    Then SmoothLingua ordering heading "group-four" should be "<task> 4" and no separate score

    Examples:
      | lang | task    | done   | redo             | two                 | three               | four                | correct | completion    | score                      | one_score                | two_score                | three_score              | four_score               | standalone    |
      | en   | Task    | Done   | Redo             | 1:1,2:1,3:1        | 1:1,2:2             |                     | 10      | not completed | 10 of 20 correct (50.00%)  | 5 of 5 correct (100.00%) | 3 of 5 correct (60.00%)  | 2 of 5 correct (40.00%)  | 0 of 5 correct (0.00%)   | Exercise 13   |
      | ru   | Задание | Готово | Выполнить заново | 1:1,2:1,3:1        | 1:1,2:2             | 1:1                 | 11      | completed     | Верно: 11 из 20 (55,00%)   | Верно: 5 из 5 (100,00%)  | Верно: 3 из 5 (60,00%)   | Верно: 2 из 5 (40,00%)   | Верно: 1 из 5 (20,00%)   | Упражнение 13 |
      | ru   | Задание | Готово | Выполнить заново | 1:1,2:1,3:1,4:1,5:1 | 1:1,2:2,3:3,4:4,5:5 | 1:1,2:1,3:1,4:1,5:1 | 20      | completed     | Верно: 20 из 20 (100,00%)  | Верно: 5 из 5 (100,00%)  | Верно: 5 из 5 (100,00%)  | Верно: 5 из 5 (100,00%)  | Верно: 5 из 5 (100,00%)  | Упражнение 13 |
      | en   | Task    | Done   | Redo             | 1:1,2:1,3:1,4:1,5:1 | 1:2,2:3,3:4,4:5,5:1 | 1:1,2:1,3:1,4:1,5:1 | 15      | completed     | 15 of 20 correct (75.00%)  | 5 of 5 correct (100.00%) | 5 of 5 correct (100.00%) | 0 of 5 correct (0.00%)   | 5 of 5 correct (100.00%) | Exercise 13   |

  @sl_s05
  Scenario Outline: Each standalone widget praises only the exact accepted result in both player modes
    Given the SmoothLingua submission fixture "perfect-widgets" is published as "Perfect work" in course "SUB"
    And I log in as "robin"
    And I open "Perfect work" with the SmoothLingua page query "pageid=main"
    And the SmoothLingua document language should be "en"
    And the SmoothLingua navigation mode should be "contents"
    And I open SmoothLingua work "<source>"
    Then SmoothLingua work "<source>" should have no perfect result
    When I enter the "exact" standalone response in SmoothLingua work "<source>"
    And I activate "Done" in SmoothLingua work "<source>"
    Then SmoothLingua work "<source>" should show the score "<total> of <total> correct (100.00%)"
    And SmoothLingua work "<source>" should show exactly one perfect result "Well done!" beside "Redo"
    When I activate "Redo" in SmoothLingua work "<source>"
    Then "Done" should be available in SmoothLingua work "<source>"
    And SmoothLingua work "<source>" should have no perfect result
    When I reload the page
    And I open SmoothLingua work "<source>"
    Then SmoothLingua work "<source>" should show exactly one perfect result "Well done!" beside "Redo"
    When I log out
    And the test user "robin" has Moodle profile language "ru"
    And I log in as "robin"
    And I save my SmoothLingua profile navigation as "panel" through Moodle preferences
    And I open "Perfect work" with the SmoothLingua page query "pageid=main"
    And I open SmoothLingua work "<source>"
    Then the SmoothLingua document language should be "ru"
    And the SmoothLingua navigation mode should be "panel"
    And SmoothLingua work "<source>" should show exactly one perfect result "Отлично!" beside "Выполнить заново"
    When I activate "Выполнить заново" in SmoothLingua work "<source>"
    Then "Готово" should be available in SmoothLingua work "<source>"
    When I enter the "exact" standalone response in SmoothLingua work "<source>"
    And I activate "Готово" in SmoothLingua work "<source>"
    Then SmoothLingua work "<source>" should show the score "Верно: <total> из <total> (100,00%)"
    And SmoothLingua work "<source>" should show exactly one perfect result "Отлично!" beside "Выполнить заново"
    When I activate "Выполнить заново" in SmoothLingua work "<source>"
    Then "Готово" should be available in SmoothLingua work "<source>"
    When I enter the "inexact" standalone response in SmoothLingua work "<source>"
    And I activate "Готово" in SmoothLingua work "<source>"
    Then SmoothLingua work "<source>" should show the score "<partial>"
    And SmoothLingua work "<source>" should have no perfect result
    And SmoothLingua activity "SLPW1" should have these saved scores for "robin":
      | correct   | total   |
      | <total>   | <total> |
      | <total>   | <total> |
      | <correct> | <total> |
    When I reload the page
    And I open SmoothLingua work "<source>"
    Then SmoothLingua work "<source>" should show the score "<partial>"
    And SmoothLingua work "<source>" should have no perfect result

    Examples:
      | source           | total | correct | partial                  |
      | perfect-question | 1     | 0       | Верно: 0 из 1 (0,00%)    |
      | perfect-inline   | 1     | 0       | Верно: 0 из 1 (0,00%)    |
      | perfect-single   | 1     | 0       | Верно: 0 из 1 (0,00%)    |
      | perfect-multiple | 1     | 0       | Верно: 0 из 1 (0,00%)    |
      | perfect-matching | 3     | 2       | Верно: 2 из 3 (66,67%)   |
      | perfect-numbered | 2     | 1       | Верно: 1 из 2 (50,00%)   |
      | perfect-named    | 2     | 1       | Верно: 1 из 2 (50,00%)   |

  @sl_s06
  Scenario: A perfect mixed task keeps manual answers separate and never praises manual-only work
    Given the test user "robin" has Moodle profile language "ru"
    And the SmoothLingua submission fixture "fieldwork" is published as "Fieldwork" in course "SUB"
    And I am on the "SLOA1" "activity" page logged in as "robin"
    And I choose the Moodle plain text editor in my user preferences
    And I open "Fieldwork" with the SmoothLingua page query "pageid=main"
    And I open SmoothLingua work "mixed-exercise"
    When I enter "cedar" in input "1" of SmoothLingua node "mixed-checked"
    And I enter "cedar" in input "1" of SmoothLingua node "mixed-inline"
    And I enter "A field observation" in input "1" of SmoothLingua node "mixed-free"
    And I activate "Готово" in SmoothLingua work "mixed-exercise"
    Then the SmoothLingua document language should be "ru"
    And SmoothLingua work "mixed-exercise" should show the score "Верно: 2 из 2 (100,00%)"
    And SmoothLingua work "mixed-exercise" should show exactly one perfect result "Отлично!" beside "Выполнить заново"
    And SmoothLingua node "mixed-free" should have no feedback marks
    When I activate "Выполнить заново" in SmoothLingua work "mixed-exercise"
    And I enter "cedar" in input "1" of SmoothLingua node "mixed-checked"
    And I enter "willow" in input "1" of SmoothLingua node "mixed-inline"
    And I enter "Another observation" in input "1" of SmoothLingua node "mixed-free"
    And I activate "Готово" in SmoothLingua work "mixed-exercise"
    Then SmoothLingua work "mixed-exercise" should show the score "Верно: 1 из 2 (50,00%)"
    And SmoothLingua work "mixed-exercise" should have no perfect result
    When I open SmoothLingua work "manual-question"
    And I enter "Manual only" in input "1" of SmoothLingua node "manual-question"
    And I activate "Готово" in SmoothLingua work "manual-question"
    Then SmoothLingua work "manual-question" should be completed
    And SmoothLingua work "manual-question" should have no score
    And SmoothLingua work "manual-question" should have no perfect result

    When I open SmoothLingua work "manual-editor"
    And I enter "Accepted manual response" in input "1" of SmoothLingua node "manual-editor"
    And I activate "Готово" in SmoothLingua work "manual-editor"
    Then SmoothLingua work "manual-editor" should be completed
    And SmoothLingua work "manual-editor" should have no score
    And SmoothLingua work "manual-editor" should have no perfect result
    And SmoothLingua input "1" of "manual-editor" should be read-only with value "Accepted manual response"

  @sl_s03
  Scenario Outline: Checked question and inline marks remain separate from the manual answer in a later step
    Given the test user "robin" has Moodle profile language "<lang>"
    And the SmoothLingua submission fixture "step-awards" is published as "Step awards" in course "SUB"
    And I log in as "robin"
    And I choose the Moodle plain text editor in my user preferences
    And I open "Step awards" with the SmoothLingua page query "pageid=main"
    And the SmoothLingua document language should be "<lang>"
    And I open SmoothLingua work "semantic-steps"
    When I enter "cedar" in input "1" of SmoothLingua node "semantic-question"
    And I enter "willow" in input "1" of SmoothLingua node "semantic-inline"
    And I activate "<step>" in SmoothLingua work "semantic-first"
    Then SmoothLingua work "semantic-first" should show the score "<low>"
    And the SmoothLingua question "semantic-question" should have the mark "<correct>" beside its H6 label
    And SmoothLingua work "semantic-first" should have no perfect result
    When I activate "<redo_step>" in SmoothLingua work "semantic-first"
    Then "<step>" should be available in SmoothLingua work "semantic-first"
    And SmoothLingua node "semantic-question" should have no feedback marks
    When I enter "cedar" in input "1" of SmoothLingua node "semantic-question"
    And I enter "cedar" in input "1" of SmoothLingua node "semantic-inline"
    And I activate "<step>" in SmoothLingua work "semantic-first"
    Then SmoothLingua work "semantic-first" should show the score "<passing>"
    And SmoothLingua work "semantic-first" should have no perfect result
    And SmoothLingua step "semantic-last" should own the focus
    And "<next>" should be unavailable in SmoothLingua work "semantic-first"
    And "<step>" should be available in SmoothLingua work "semantic-last"
    And "[data-sl-node-source='semantic-last'] button[data-sl-work-action='check'][aria-label='<step> — Semantic steps — Semantic last']" "css_element" should exist
    When I enter "Manual observation" in input "1" of SmoothLingua node "semantic-editor"
    And I activate "<step>" in SmoothLingua work "semantic-last"
    Then SmoothLingua work "semantic-last" should have no score
    And SmoothLingua work "semantic-last" should have no perfect result
    And I should see "Manual observation" in the "[data-sl-node-source='semantic-editor']" "css_element"
    When I activate "<done>" in SmoothLingua work "semantic-steps"
    Then SmoothLingua work "semantic-steps" should show the score "<passing>"
    And SmoothLingua work "semantic-steps" should have no perfect result
    When I reload the page
    And I open SmoothLingua work "semantic-steps"
    Then SmoothLingua work "semantic-steps" should show the score "<passing>"
    When I activate "<redo>" in SmoothLingua work "semantic-steps"
    Then SmoothLingua work "semantic-steps" should have no perfect result

    Examples:
      | lang | step          | redo_step            | correct | low                     | passing                 | next          | done                    | redo                            |
      | en   | Done step     | Redo step            | Correct | 1 of 3 correct (33.33%) | 2 of 3 correct (66.67%) | Next step     | Done exercise           | Redo exercise                   |
      | ru   | Завершить шаг | Выполнить шаг заново | Верно   | Верно: 1 из 3 (33,33%)   | Верно: 2 из 3 (66,67%)   | Следующий шаг | Завершить упражнение   | Выполнить упражнение заново     |

  @sl_s04
  Scenario Outline: A free variant changes only the selected work and preserves numbering across its fragment
    Given the test user "robin" has Moodle profile language "<lang>"
    And the SmoothLingua submission fixture "numbered-work-variant" is published as "Numbered routes" in course "SUB"
    And I log in as "robin"
    And I save my SmoothLingua profile navigation as "<mode>" through Moodle preferences
    And I open "Numbered routes" with the SmoothLingua page query "pageid=main"
    And I open SmoothLingua work "neighbour-owner"
    And I enter "Independent draft" in input "1" of SmoothLingua node "neighbour-input"
    And I remember the live SmoothLingua field "Independent observation"
    And I open SmoothLingua work "route-owner"
    When I press "Ridge route"
    And I enter "Ridge draft" in input "1" of SmoothLingua node "ridge-input"
    Then the SmoothLingua document language should be "<lang>"
    And SmoothLingua ordering heading "ordering-before" should be "<task> 1" and no separate score
    And SmoothLingua ordering heading "ordering-ridge" should be "<task> 2" and no separate score
    And SmoothLingua ordering heading "ordering-after" should be "<task> 4" and no separate score
    When I press "Marsh route"
    Then SmoothLingua ordering heading "ordering-marsh" should be "<task> 3" and no separate score
    And SmoothLingua ordering heading "ordering-after" should be "<task> 4" and no separate score
    And "[data-sl-node-source='ordering-ridge']" "css_element" should not exist
    And "[data-sl-node-source='multifill-marsh'] h6" "css_element" should exist
    And SmoothLingua input "1" of "marsh-input" should be editable with value ""
    When I press "Ridge route"
    Then SmoothLingua ordering heading "ordering-ridge" should be "<task> 2" and no separate score
    And SmoothLingua input "1" of "ridge-input" should be editable with value "Ridge draft"
    And the visible SmoothLingua field "Independent observation" should be the remembered DOM node
    And SmoothLingua input "1" of "neighbour-input" should be editable with value "Independent draft"

    Examples:
      | mode     | lang | task    |
      | contents | en   | Task    |
      | panel    | ru   | Задание |
