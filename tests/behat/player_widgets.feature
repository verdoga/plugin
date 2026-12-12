@mod @mod_smoothlingua @javascript
Feature: Practise with local SmoothLingua fields and read my recorded work
  As an enrolled learner
  I want to type in the author's text, make choices and arrange items using the keyboard
  So that I can explore an exercise and distinguish my current draft from an earlier response

  # Journal has two direct bodies, the first beginning with LF. Numbered places has Oak, Ash, Elm,
  # no authored positions. Named groups has two items both named Leaf, and positions named 2 then 1.
  # Each leaf has its own hint. Identical option hints in More than one are intentional.
  # Observe actual network traffic and storage in the learner session. Reject learning POSTs, draft payloads, local or
  # session storage of answers, grade/completion/review writes and submission controls. A Moodle view event is expected.
  # Saved marks come only from the seeded records. The shared learning-state snapshot compares row values as well as counts.
  Background:
    Given the following "users" exist:
      | username | firstname | lastname | email             | lang |
      | robin    | Robin     | Reed     | robin@example.com | en   |
      | wren     | Wren      | Wood     | wren@example.com  | en   |
    And the following "courses" exist:
      | fullname     | shortname | format |
      | Course Cedar | CEDAR     | topics |
    And the following "course enrolments" exist:
      | user  | course | role    |
      | robin | CEDAR  | student |
      | wren  | CEDAR  | student |
    And the SmoothLingua widget lesson is published as "Field notebook" in course "CEDAR"

  Scenario: A textarea preserves the leading newline, internal blank line and editable underscores
    Given I am on the "widgetlab" "activity" page logged in as "robin"
    And I press "Journal"
    And I record the SmoothLingua learning state in "Field notebook"
    And I start observing SmoothLingua widget actions
    # The blank line immediately after the opening delimiter is part of the authored value.
    Then the SmoothLingua native textarea in "Journal" should contain exactly:
      """

      First _____

      Last line
      """
    When I set the field "Response" in the "//*[@data-sl-entry='exercise'][.//button[contains(normalize-space(.),'Journal')]]" "xpath_element" to "Rewritten journal"
    And I press "Journal"
    And I press "Journal"
    Then the SmoothLingua native textarea in "Journal" should contain exactly:
      """
      Rewritten journal
      """
    And I should see "Journal hint"
    And I should see "Notes after the journal"
    And the SmoothLingua widget actions should have made no learning writes or persistent drafts
    And the SmoothLingua learning state in "Field notebook" should match the recorded state

  Scenario: Duplicate options retain separate labels, hints and native keyboard choices
    Given I am on the "widgetlab" "activity" page logged in as "robin"
    And I press "Fieldwork"
    And I record the SmoothLingua learning state in "Field notebook"
    And I start observing SmoothLingua widget actions
    And I set the field "What grows here?" to "Local fern"
    And I set the focus on the "What grows here?" "field"
    And I press the enter key
    # Each row represents a fieldset with a real legend. Commas list values in author order. Verify label associations,
    # unique IDs and radio group names, duplicate option numbers in accessible names and hints beside their owners.
    Then the SmoothLingua native choice groups in "Fieldwork" should match:
      | legend        | type     | labels            | option hints                     |
      | Pick one      | radio    | Oak, Ash, Ash     | Oak clue, First ash, Second ash  |
      | More than one | checkbox | Leaf, Leaf, Fruit | Leaf clue, Leaf clue, Fruit clue |
      | Upper branch  | radio    | Green, Gold       | Green clue, Gold clue            |
      | Lower branch  | radio    | Green, Gold       | Green clue, Gold clue            |
      | Last branch   | radio    | Green, Gold       | Green clue, Gold clue            |
    When I set the focus on the "//fieldset[legend[contains(.,'Pick one')]]//input[@type='radio'][contains(@id,'-choice-3')]" "xpath_element"
    And I press the space key
    And I set the focus on the "//fieldset[legend[contains(.,'More than one')]]//input[contains(@id,'-choice-2')]" "xpath_element"
    And I press the space key
    And I set the focus on the "//fieldset[legend[contains(.,'More than one')]]//input[contains(@id,'-choice-3')]" "xpath_element"
    And I press the space key
    And I set the focus on the "//fieldset[legend[contains(.,'More than one')]]//input[contains(@id,'-choice-3')]" "xpath_element"
    And I press the space key
    And I set the focus on the "//fieldset[legend[contains(.,'Upper branch')]]//input[contains(@id,'-choice-2')]" "xpath_element"
    And I press the space key
    And I set the focus on the "//fieldset[legend[contains(.,'Lower branch')]]//input[contains(@id,'-choice-2')]" "xpath_element"
    And I press the space key
    Then the SmoothLingua selected original option numbers in "Fieldwork" should match:
      | Pick one      | 3 |
      | More than one | 2 |
      | Upper branch  | 2 |
      | Lower branch  | 2 |
      | Last branch   |   |
    And I set the focus on the "//fieldset[legend[contains(.,'Pick one')]]//input[contains(@id,'-choice-1')]" "xpath_element"
    And I press the space key
    And I set the focus on the "//fieldset[legend[contains(.,'More than one')]]//input[contains(@id,'-choice-1')]" "xpath_element"
    And I press the space key
    And I press "Fieldwork"
    And I press "Fieldwork"
    And the field "What grows here?" matches value "Local fern"
    And the SmoothLingua selected original option numbers in "Fieldwork" should match:
      | Pick one      | 1    |
      | More than one | 1, 2 |
      | Upper branch  | 2    |
      | Lower branch  | 2    |
      | Last branch   |      |
    And the SmoothLingua widget actions should have made no learning writes or persistent drafts
    And the SmoothLingua learning state in "Field notebook" should match the recorded state

  Scenario: Numbered destinations replace a bank item, swap two placed items and restore the bank
    Given I am on the "widgetlab" "activity" page logged in as "robin"
    And I change the viewport size to "320x720" without runtime scaling
    And I press "Numbered places"
    And "//h6[normalize-space(.)='Unassigned']" "xpath_element" should be visible
    And "//h6[normalize-space(.)='Positions']" "xpath_element" should be visible
    And I record the SmoothLingua learning state in "Field notebook"
    And I start observing SmoothLingua widget actions
    And I remember the SmoothLingua ordering bank and item nodes in "Numbered places"
    And trying a SmoothLingua destination without a selection in "Numbered places" should leave the bank and positions unchanged
    # Reach named controls via real Tab/Shift+Tab and activate with WebDriver keys. Never move an item from test code.
    # After each key compare the pressed item, real list children, focused control, one persistent live region and its
    # nonempty updates after focus. Each meaningful action emits once, including identical successive reset messages.
    # Check that the ordinary bank count and every item have no additional live region or repeated spoken location.
    # Position 3 stays empty throughout. A dash denotes no item. Bank order is the original shuffle restricted to current members.
    When I operate the SmoothLingua ordering in "Numbered places" by keyboard using "numbered-keys"
    Then the SmoothLingua ordering operation trace in "Numbered places" should match:
      | focus           | selected | position 1 | position 2 | bank count | notice concerns                  |
      | Oak             | Oak      | -          | -          | 3          | Oak                              |
      | Oak             | -        | -          | -          | 3          | Oak                              |
      | Ash             | Ash      | -          | -          | 3          | Ash                              |
      | Ash             | -        | -          | -          | 3          | Ash                              |
      | Oak             | Oak      | -          | -          | 3          | Oak                              |
      | Ash             | Ash      | -          | -          | 3          | Ash                              |
      | Ash             | -        | -          | Ash        | 2          | Ash, Position 2                  |
      | Oak             | Oak      | -          | Ash        | 2          | Oak                              |
      | Oak             | -        | -          | Oak        | 2          | Oak, Position 2, Ash, Unassigned |
      | Ash             | Ash      | -          | Oak        | 2          | Ash                              |
      | Ash             | -        | Ash        | Oak        | 1          | Ash, Position 1                  |
      | Ash             | Ash      | Ash        | Oak        | 1          | Ash                              |
      | Ash             | -        | Oak        | Ash        | 1          | Ash, Position 2, Oak, Position 1 |
      | Ash             | Ash      | Oak        | Ash        | 1          | Ash                              |
      | Ash             | -        | Oak        | Ash        | 1          | Selection cleared, Ash           |
      | Ash             | Ash      | Oak        | Ash        | 1          | Ash                              |
      | Ash             | -        | Oak        | -          | 2          | Ash, Unassigned                  |
      | Oak             | Oak      | Oak        | -          | 2          | Oak                              |
      | Reset positions | -        | -          | -          | 3          | 3                                |
      | Reset positions | -        | -          | -          | 3          | 3                                |
    And the SmoothLingua ordering bank in "Numbered places" should contain its original nodes in the remembered order
    And the SmoothLingua widget actions should have made no learning writes or persistent drafts
    And the SmoothLingua learning state in "Field notebook" should match the recorded state

  Scenario: Authored numeric groups accept duplicate items independently and leave neighbouring widgets alone
    Given I am on the "widgetlab" "activity" page logged in as "robin"
    And I press "Fieldwork"
    And I set the field "What grows here?" to "Keep this draft"
    And I press "Numbered places"
    And I place the SmoothLingua ordering item "Oak" in "Position 2"
    And I press "Named groups"
    And "//h6[normalize-space(.)='Groups']" "xpath_element" should be visible
    And the SmoothLingua ordering hints in "Named groups" should belong to these original instances:
      | kind        | number | hint              |
      | item        | 1      | First leaf clue   |
      | item        | 2      | Second leaf clue  |
      | destination | 1      | First group clue  |
      | destination | 2      | Second group clue |
    And I remember the SmoothLingua ordering bank and item nodes in "Named groups"
    And I record the SmoothLingua learning state in "Field notebook"
    And I start observing SmoothLingua widget actions
    When I operate the SmoothLingua ordering in "Named groups" by keyboard using "named-keys"
    Then the SmoothLingua ordering operation trace in "Named groups" should match:
      | focus         | selected | group 2 | group 1 | bank count | notice concerns  |
      | Leaf (item 1) | 1        | -       | -       | 2          | Leaf             |
      | Leaf (item 1) | -        | 1       | -       | 1          | Leaf, 2          |
      | Leaf (item 2) | 2        | 1       | -       | 1          | Leaf             |
      | Leaf (item 2) | -        | 1, 2    | -       | 0          | Leaf, 2          |
      | Leaf (item 2) | 2        | 1, 2    | -       | 0          | Leaf             |
      | Leaf (item 2) | -        | 1       | 2       | 0          | Leaf, 1          |
      | Leaf (item 2) | 2        | 1       | 2       | 0          | Leaf             |
      | Leaf (item 2) | -        | 1       | -       | 1          | Leaf, Unassigned |
    And I press "Named groups"
    And I press "Named groups"
    And the SmoothLingua ordering item "Leaf (item 1)" should be in "2"
    And I click on "Reset positions" "button" in the "//*[@data-sl-entry='exercise'][.//button[contains(normalize-space(.),'Named groups')]]" "xpath_element"
    And the SmoothLingua ordering bank in "Named groups" should contain its original nodes in the remembered order
    And the SmoothLingua ordering item "Oak" should be in "Position 2"
    And the field "What grows here?" matches value "Keep this draft"
    And the SmoothLingua widget actions should have made no learning writes or persistent drafts
    And the SmoothLingua learning state in "Field notebook" should match the recorded state

  Scenario: A file within an exercise keeps its own download and the child material keeps its own card
    Given I am on the "widgetlab" "activity" page logged in as "robin"
    And I press "Attached worksheet"
    And I record the SmoothLingua learning state in "Field notebook"
    And I start observing SmoothLingua widget actions
    Then the SmoothLingua inline phrase in "Attached worksheet" should read exactly:
      """
      [1] / [2]
      """
    And I should see "media hint" in the "//*[@data-sl-entry='exercise'][.//button[contains(normalize-space(.),'Attached worksheet')]]" "xpath_element"
    # Inspect also closed action menus, follow the real card link and check the title and contents of its own document.
    And the only SmoothLingua new-tab card destination in "Attached worksheet" should open "Field guide"
    And the SmoothLingua file action for "sample.txt" in "Attached worksheet" should return these exact UTF-8 bytes:
      """
      sample
      """
    And the authenticated SmoothLingua document and player data should omit:
      | media-key         |
      | Closed key marker |
    And the SmoothLingua widget actions should have made no learning writes or persistent drafts
    And the SmoothLingua learning state in "Field notebook" should match the recorded state

  Scenario: Read my last confirmed sparse work and distinguish zero checked units from unknown results
    # Prepare genuine 0.1.2 attempt, response and responsevalue rows before recording the state.
    # Robin also has an older accepted answer, a newer draft, and Wren has a different accepted answer.
    Given the SmoothLingua widget lesson "Field notebook" has these recorded responses using "recorded-responses"
    And I record the SmoothLingua learning state in "Field notebook"
    When I am on the "widgetlab" "activity" page logged in as "robin"
    And I press "Recorded sounds"
    And I press "Manual report"
    And I press "Unknown report"
    And I start observing SmoothLingua widget actions
    Then the SmoothLingua read-only fields and adjacent recorded marks should match:
      | exercise        | input | value              | mark      |
      | Recorded sounds | 1     | First saved        | Correct   |
      | Recorded sounds | 2     |                    |           |
      | Recorded sounds | 3     | Third saved        | Incorrect |
      | Manual report   | 1     | Manual observation |           |
      | Unknown report  | 1     | Unchecked note     |           |
    And I should see "1 of 2 correct (50.00%)" in the "//*[@data-sl-entry='exercise'][.//button[contains(.,'Recorded sounds')]]" "xpath_element"
    And I should see "Completed" in the "//*[@data-sl-entry='exercise'][.//button[contains(.,'Recorded sounds')]]" "xpath_element"
    And I should see "No automatic check result" in the "//*[@data-sl-entry='exercise'][.//button[contains(.,'Manual report')]]" "xpath_element"
    And I should not see "%" in the "//*[@data-sl-entry='exercise'][.//button[contains(.,'Manual report')]]" "xpath_element"
    And I should not see "%" in the "//*[@data-sl-entry='exercise'][.//button[contains(.,'Unknown report')]]" "xpath_element"
    And I should not see "No automatic check result" in the "//*[@data-sl-entry='exercise'][.//button[contains(.,'Unknown report')]]" "xpath_element"
    And the authenticated SmoothLingua document and player data should omit:
      | Old answer marker  |
      | Unsubmitted marker |
      | Other owner marker |
    And the SmoothLingua widget actions should have made no learning writes or persistent drafts
    And the SmoothLingua learning state in "Field notebook" should match the recorded state

  Scenario Outline: An ambiguous first multifill response stays in history after a change of mode
    Given the SmoothLingua widget lesson "Field notebook" is republished from "<former>" to "<current>" for "Changing form" with one accepted answer "hello" at input "1"
    And I record the SmoothLingua learning state in "Field notebook"
    When I am on the "widgetlab" "activity" page logged in as "robin"
    And I press "Changing form"
    Then the SmoothLingua task "Changing form" should show one separate saved response for input "1" with text "hello" and no mark
    And every current SmoothLingua field in "Changing form" should be read-only and omit "hello"
    And the SmoothLingua learning state in "Field notebook" should match the recorded state

    Examples:
      | former   | current  |
      | textarea | inline   |
      | inline   | textarea |

  Scenario: A saved child that has moved to another task keeps the former owner's history
    Given the SmoothLingua widget lesson "Field notebook" moves a previously recorded question from "Old home" to "New home" for "robin"
    And I record the SmoothLingua learning state in "Field notebook"
    When I am on the "widgetlab" "activity" page logged in as "robin"
    And I press "New home"
    And the field "Notebook question" matches value ""
    And I set the field "Notebook question" to "New notebook draft"
    Then the field "Notebook question" matches value "New notebook draft"
    And the SmoothLingua task "New home" should show one separate saved response for input "1" with text "Old notebook entry" from "old-home"
    And I should not see "Completed" in the "//*[@data-sl-entry='exercise'][.//button[contains(.,'New home')]]" "xpath_element"
    And the authenticated SmoothLingua document and player data should omit:
      | New owner's closed answer |
    And the SmoothLingua learning state in "Field notebook" should match the recorded state

  Scenario: Switching free variants hides draft controls from the keyboard and keeps their DOM values
    Given I am on the "widgetlab" "activity" page logged in as "robin"
    And I press "Grove"
    And I press "Grove notes"
    And I set the field "Grove question" to "Draft in the grove"
    And I remember the live SmoothLingua field "Grove question"
    And I record the SmoothLingua learning state in "Field notebook"
    And I start observing SmoothLingua widget actions
    When I press "Brook"
    Then the remembered SmoothLingua field should be connected and excluded from tab order and the accessibility tree
    And I press "Brook notes"
    And I set the field "Brook question" to "Draft by the brook"
    And I press "Grove"
    And the field "Grove question" matches value "Draft in the grove"
    And the visible SmoothLingua field "Grove question" should be the remembered DOM node
    And I press "Brook"
    And the field "Brook question" matches value "Draft by the brook"
    And the SmoothLingua widget actions should have made no learning writes or persistent drafts
    And I reload the page
    And I press "Grove"
    And I press "Grove notes"
    And the field "Grove question" matches value ""
    And the SmoothLingua learning state in "Field notebook" should match the recorded state

  Scenario: Prepared blanks render both field modes and isolate a corrupt sibling
    Given the SmoothLingua widget lesson "Field notebook" has prepared blanks with one damaged sibling
    And I record the SmoothLingua learning state in "Field notebook"
    When I am on the "widgetlab" "activity" page logged in as "robin"
    And I press "Prepared journal"
    And I press "Prepared inline"
    And I press "Broken blanks"
    Then the SmoothLingua native textarea in "Prepared journal" should contain exactly:
      """
      _____ {literal} _____ _____
      """
    And the SmoothLingua inline phrase in "Prepared inline" should read exactly:
      """
      First [1] then [2].
      """
    And I should see "The fields for this exercise could not be displayed." in the "//*[@data-sl-entry='exercise'][.//button[contains(.,'Broken blanks')]]" "xpath_element"
    And the authenticated SmoothLingua document and player data should omit:
      | PROJECTION-KEY-ONE |
      | PROJECTION-KEY-TWO |
    And the SmoothLingua learning state in "Field notebook" should match the recorded state

  Scenario: A damaged current publication denies access until a valid publication replaces it
    Given I am on the "widgetlab" "activity" page logged in as "robin"
    And I press "Fieldwork"
    And I should see "What grows here?"
    When the current SmoothLingua publication of "Field notebook" has a damaged format marker
    Then reading SmoothLingua lesson "Field notebook" should reject the damaged publication and omit "What grows here?"
    When the SmoothLingua widget lesson is published as "Field notebook" in course "CEDAR"
    And I am on the "widgetlab" "activity" page
    And I press "Fieldwork"
    Then I should see "What grows here?"

  Scenario: A saved erroneous choice and a saved group placement use their original instance numbers
    # Both checkbox labels are Leaf. Both item labels are Seed. Positions are 2, 1 in that authored order.
    # These responses have no individual group or placement marks. Position 1 is the instance index.
    Given the SmoothLingua widget lesson "Field notebook" has these accepted choices and placements for "robin" using "recorded-choices"
    And I record the SmoothLingua learning state in "Field notebook"
    When I am on the "widgetlab" "activity" page logged in as "robin"
    And I press "Recorded check"
    And I press "Recorded group"
    Then the disabled SmoothLingua choices in "Recorded check" should match:
      | original option | selected | mark      |
      | 1               | no       |           |
      | 2               | yes      | Incorrect |
    And I should not see "Missing" in the "//*[@data-sl-entry='exercise'][.//button[contains(.,'Recorded check')]]" "xpath_element"
    And the saved SmoothLingua ordering in "Recorded group" should match:
      | original item | position index | place index | mark |
      | 1             |                |             |      |
      | 2             | 1              | 1           |      |
    And the SmoothLingua learning state in "Field notebook" should match the recorded state
