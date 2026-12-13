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
    And SmoothLingua work "standalone-textarea" should be completed
    And SmoothLingua activity "Score coverage" should have these saved scores for "robin":
      | correct | total |
      | 0       | 0     |
    When I reload the page
    And I open SmoothLingua work "standalone-textarea"
    Then SmoothLingua input "1" of "standalone-textarea" should be read-only with value ""
    And SmoothLingua work "standalone-textarea" should have no score
    And SmoothLingua node "standalone-textarea" should have no feedback marks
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
    And SmoothLingua work "standalone-textarea" should be completed
    And SmoothLingua has "1" submitted attempts for "robin" in activity "Score coverage"
    And SmoothLingua activity "Score coverage" should have these saved scores for "robin":
      | correct | total |
      | 0       | 0     |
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
    And SmoothLingua page "Threshold practice" should be completed in both page navigations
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
    And SmoothLingua page "Threshold practice" should be not completed in both page navigations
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

  @b29
  Scenario: An older form cannot replace a submission from a separate session for the same learner
    Given the SmoothLingua submission fixture "retry" is published as "Retry practice" in course "SUB"
    And I am on the "SLI1" "activity" page logged in as "robin"
    And I open SmoothLingua work "retry-owner"
    And I enter "cedar" in input "1" of SmoothLingua node "retry-value"
    And I open the same SmoothLingua activity in a separate Moodle session for "robin"
    And I open SmoothLingua work "retry-owner"
    And I enter "willow" in input "1" of SmoothLingua node "retry-value"
    When I return to the "first" SmoothLingua learner session
    And I activate "Done" in SmoothLingua work "retry-owner"
    Then SmoothLingua work "retry-owner" should show the score "1 of 1 correct (100.00%)"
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

  @b38
  Scenario: A saved 5001 out of 10000 score is formatted as 50.01 percent
    Given the SmoothLingua submission fixture "retry" is published as "Retry practice" in course "SUB"
    And SmoothLingua activity "SLI1" has a historical score "5001" of "10000" for "robin"
    When I am on the "SLI1" "activity" page logged in as "robin"
    And I open SmoothLingua work "retry-owner"
    Then SmoothLingua work "retry-owner" should show the score "5001 of 10000 correct (50.01%)"
    And SmoothLingua work "retry-owner" should be completed
    And "Redo" should be available in SmoothLingua work "retry-owner"
