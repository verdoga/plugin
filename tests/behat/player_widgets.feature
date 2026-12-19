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
    Given I log in as "robin"
    And I choose the Moodle plain text editor in my user preferences
    And I am on the "widgetlab" "activity" page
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
    # Count the canonical address even inside a closed menu, then open that same card action.
    And the only new-tab material action in exercise "attached" belongs to node "guide"
    And I remember the current SmoothLingua lesson window
    When I focus the Moodle action menu for SmoothLingua node "guide"
    And I press the enter key
    And the open SmoothLingua menu should belong only to node "guide" with actions "Show in new tab"
    And I click on "Show in new tab" "link" in the ".dropdown-menu.show" "css_element"
    And I switch to a second window
    Then the visible literal material title of "guide" is "Field guide"
    And the standalone SmoothLingua widget material should have HTTP 200 and an H3 of type "Text"
    And I should see "Field guide contents."
    When I return from the material card to the remembered SmoothLingua lesson window
    Then the SmoothLingua file action for "sample.txt" in "Attached worksheet" should return these exact UTF-8 bytes:
      """
      sample
      """
    And the authenticated SmoothLingua document and player data should omit:
      | media-key         |
      | Closed key marker |
    And the SmoothLingua widget actions should have made no learning writes or persistent drafts except for bound Moodle TinyMCE autosave
    And the SmoothLingua learning state in "Field notebook" should match the recorded state

  Scenario: Read my last confirmed sparse work and distinguish zero checked units from unknown results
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

  Scenario Outline: An accepted multifill response remains separate from the current fields after a change of mode
    Given SmoothLingua publishes multifill mode "<former>" in Field notebook revision "2" in course "CEDAR"
    And I log in as "robin"
    And I choose the Moodle plain text editor in my user preferences
    And I open "Field notebook" with the SmoothLingua page query "pageid=field"
    And I open SmoothLingua work "changing"
    When I enter "hello" in input "1" of SmoothLingua node "changing-input"
    And I activate "Done" in SmoothLingua work "changing"
    Then "Redo" should be available in SmoothLingua work "changing"
    And SmoothLingua input "1" of "changing-input" should be read-only with value "hello"
    When SmoothLingua publishes multifill mode "<current>" in Field notebook revision "3" in course "CEDAR"
    And I record the SmoothLingua learning state in "Field notebook"
    And I open "Field notebook" with the SmoothLingua page query "pageid=field"
    And I open SmoothLingua work "changing"
    Then "Redo" should be available in SmoothLingua work "changing"
    And SmoothLingua multifill "changing-input" in "<current>" mode should keep "hello" and mark "<mark>" only in field "1" history
    And the SmoothLingua learning state in "Field notebook" should match the recorded state
    When I activate "Redo" in SmoothLingua work "changing"
    Then "Done" should be available in SmoothLingua work "changing"
    And SmoothLingua input "1" of "changing-input" should be editable with value "<initial>"

    Examples:
      | former   | current  | mark      | initial           |
      | textarea | inline   |           |                   |
      | inline   | textarea | Incorrect | Observation _____ |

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
    When I log in as "robin"
    And I choose the Moodle plain text editor in my user preferences
    And I am on the "widgetlab" "activity" page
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

  @sl_w01
  Scenario Outline: Five native choice headings retain their labels and feedback on a submitted card
    Given the test user "robin" has Moodle profile language "<lang>"
    And the SmoothLingua widget semantics lesson is published in course "CEDAR"
    And I am on the "WIDGETSEMANTICS" "activity" page logged in as "robin"
    And I open SmoothLingua work "semantic-choice"
    Then the SmoothLingua document language should be "<lang>"
    And the SmoothLingua choice form in "semantic-choice" should be editable and match:
      | title      | type     | labels       | hints                         | description     | selected | mark | optionmarks |
      | North bank | radio    | Green/Gold   | Green clue/Gold clue          | Across the path |          |      |             |
      | South bank | radio    | Green/Gold   | Green clue/Gold clue          | Down the path   |          |      |             |
      | East bank  | radio    | Green/Gold   | Green clue/Gold clue          | By the stream   |          |      |             |
      | Pick one   | radio    | Oak/Ash/Ash  | Oak clue/First ash/Second ash |                 |          |      |             |
      | Pick two   | checkbox | Leaf/Leaf/Fruit | First leaf/Second leaf/Fruit clue |           |          |      |             |
    And the SmoothLingua widget icons in "semantic-choice" should be:
      | source            | title      | type       |
      | semantic-match    | North bank | <matching> |
      | semantic-single   | Pick one   | <single>   |
      | semantic-multiple | Pick two   | <multiple> |
    When I set the focus on the "[data-sl-node-source='semantic-match'] fieldset[data-sl-input-index='1'] input[data-sl-choice-index='1']" "css_element"
    And I press the space key
    And I set the focus on the "[data-sl-node-source='semantic-match'] fieldset[data-sl-input-index='2'] input[data-sl-choice-index='2']" "css_element"
    And I press the space key
    And I set the focus on the "[data-sl-node-source='semantic-single'] input[data-sl-choice-index='1']" "css_element"
    And I press the space key
    And I press the right key
    And only original options "2" should be selected for input "1" of "semantic-single"
    And I set the focus on the "[data-sl-node-source='semantic-multiple'] input[data-sl-choice-index='1']" "css_element"
    And I press the space key
    And I remember the rendered SmoothLingua widget owner "semantic-choice"
    And I activate "<done>" in SmoothLingua work "semantic-choice"
    Then the SmoothLingua widget owner "semantic-choice" should be replaced in the same document
    And SmoothLingua work "semantic-choice" should show the score "<inexact_score>"
    And SmoothLingua work "semantic-choice" should have no perfect result
    And the SmoothLingua choice form in "semantic-choice" should be accepted and match:
      | title      | type     | labels       | hints                         | description     | selected | mark        | optionmarks |
      | North bank | radio    | Green/Gold   | Green clue/Gold clue          | Across the path | 1        | <correct>   | 1 <correct> |
      | South bank | radio    | Green/Gold   | Green clue/Gold clue          | Down the path   | 2        | <incorrect> | 2 <incorrect> |
      | East bank  | radio    | Green/Gold   | Green clue/Gold clue          | By the stream   |          | <missing>   |             |
      | Pick one   | radio    | Oak/Ash/Ash  | Oak clue/First ash/Second ash |                 | 2        | <incorrect> | 2 <incorrect> |
      | Pick two   | checkbox | Leaf/Leaf/Fruit | First leaf/Second leaf/Fruit clue | <incomplete> | 1   | <incorrect> | 1 <correct> |
    When I reload the page
    And I open SmoothLingua work "semantic-choice"
    Then the SmoothLingua choice form in "semantic-choice" should be accepted and match:
      | title      | type     | labels       | hints                         | description     | selected | mark        | optionmarks |
      | North bank | radio    | Green/Gold   | Green clue/Gold clue          | Across the path | 1        | <correct>   | 1 <correct> |
      | South bank | radio    | Green/Gold   | Green clue/Gold clue          | Down the path   | 2        | <incorrect> | 2 <incorrect> |
      | East bank  | radio    | Green/Gold   | Green clue/Gold clue          | By the stream   |          | <missing>   |             |
      | Pick one   | radio    | Oak/Ash/Ash  | Oak clue/First ash/Second ash |                 | 2        | <incorrect> | 2 <incorrect> |
      | Pick two   | checkbox | Leaf/Leaf/Fruit | First leaf/Second leaf/Fruit clue | <incomplete> | 1   | <incorrect> | 1 <correct> |
    When I remember the rendered SmoothLingua widget owner "semantic-choice"
    And I activate "<redo>" in SmoothLingua work "semantic-choice"
    Then the SmoothLingua widget owner "semantic-choice" should be replaced in the same document
    And the SmoothLingua choice form in "semantic-choice" should be editable and match:
      | title      | type     | labels       | hints                         | description     | selected | mark | optionmarks |
      | North bank | radio    | Green/Gold   | Green clue/Gold clue          | Across the path |          |      |             |
      | South bank | radio    | Green/Gold   | Green clue/Gold clue          | Down the path   |          |      |             |
      | East bank  | radio    | Green/Gold   | Green clue/Gold clue          | By the stream   |          |      |             |
      | Pick one   | radio    | Oak/Ash/Ash  | Oak clue/First ash/Second ash |                 |          |      |             |
      | Pick two   | checkbox | Leaf/Leaf/Fruit | First leaf/Second leaf/Fruit clue |           |          |      |             |
    And SmoothLingua work "semantic-choice" should have no perfect result
    When I choose option "1" for input "1" of SmoothLingua node "semantic-match"
    And I choose option "1" for input "2" of SmoothLingua node "semantic-match"
    And I choose option "2" for input "3" of SmoothLingua node "semantic-match"
    And I choose option "1" for input "1" of SmoothLingua node "semantic-single"
    And I choose original options "1,2" of SmoothLingua node "semantic-multiple"
    And I activate "<done>" in SmoothLingua work "semantic-choice"
    Then SmoothLingua work "semantic-choice" should show the score "<exact_score>"
    And SmoothLingua work "semantic-choice" should show exactly one perfect result "<perfect>" beside "<redo>"
    And SmoothLingua activity "WIDGETSEMANTICS" should have these saved scores for "robin":
      | correct | total |
      | 1       | 5     |
      | 5       | 5     |
    # This uses the real saved-work reader with an existing historical-score fixture to isolate rounding.
    Given the SmoothLingua submission fixture "retry" is published as "Rounding practice" in course "CEDAR"
    And SmoothLingua activity "SLI1" has a historical score "24999" of "25000" for "robin"
    When I follow the "CEDAR" course breadcrumb
    And I am on the "SLI1" "activity" page
    And I open SmoothLingua work "retry-owner"
    Then SmoothLingua work "retry-owner" should show the score "<rounded>"
    And "<redo>" should be available in SmoothLingua work "retry-owner"
    And SmoothLingua work "retry-owner" should have no perfect result

    Examples:
      | lang | done   | redo             | matching      | single           | multiple            | correct | incorrect | missing     | incomplete                   | inexact_score           | exact_score              | perfect    | rounded                             |
      | en   | Done   | Redo             | Matching      | Single choice    | Multiple choice     | Correct | Incorrect | Missing     | The selection is incomplete. | 1 of 5 correct (20.00%) | 5 of 5 correct (100.00%)  | Well done! | 24999 of 25000 correct (100.00%)     |
      | ru   | Готово | Выполнить заново | Сопоставление | Одиночный выбор  | Множественный выбор | Верно   | Неверно   | Отсутствует | Выбор не завершён.           | Верно: 1 из 5 (20,00%)   | Верно: 5 из 5 (100,00%)   | Отлично!   | Верно: 24999 из 25000 (100,00%)      |

  @sl_w02
  Scenario Outline: Free ordering keeps native headings and original instances through keyboard and saved work
    Given the test user "robin" has Moodle profile language "<lang>"
    And the SmoothLingua widget semantics lesson is published in course "CEDAR"
    And I am on the "WIDGETSEMANTICS" "activity" page logged in as "robin"
    And I open SmoothLingua work "widget-draft-owner"
    And I enter "Unrelated draft" in input "1" of SmoothLingua node "widget-draft"
    And I open SmoothLingua work "free-order-owner"
    Then the SmoothLingua document language should be "<lang>"
    And the SmoothLingua arrangement "free-numbered" should be editable in "positions" with headings "<numbered>/<bank>/<positions>"
    And the SmoothLingua arrangement "free-named" should be editable in "groups" with headings "<named>/<bank>/<groups>"
    And the SmoothLingua widget icons in "free-order-owner" should be:
      | source        | title      | type   |
      | free-numbered | <numbered> | <type> |
      | free-named    | <named>    | <type> |
    And I remember the original bank order of SmoothLingua arrangement "<source>"
    When I use these SmoothLingua arrangement keys in "<source>":
      | control | key    |
      | item-1  | space  |
    Then SmoothLingua arrangement "<source>" should have only item "1" selected
    When I use these SmoothLingua arrangement keys in "<source>":
      | control | key    |
      | item-1  | escape |
    Then the SmoothLingua ordering "<source>" should show "<empty>"
    And SmoothLingua arrangement "<source>" should have no selected item
    When I place original SmoothLingua items "1:1,2:1" in "<source>"
    Then the SmoothLingua ordering "<source>" should show "<placed>"
    When I use these SmoothLingua arrangement keys in "<source>":
      | control | key   |
      | item-2  | enter |
      | return  | space |
    Then the SmoothLingua ordering "<source>" should show "<returned>"
    When I use these SmoothLingua arrangement keys in "<source>":
      | control | key   |
      | reset   | enter |
    Then SmoothLingua arrangement "<source>" should have its original bank order
    And the SmoothLingua ordering "<source>" should show "<empty>"
    When I place original SmoothLingua items "1:1" in "<source>"
    And I remember the rendered SmoothLingua widget owner "free-order-owner"
    And I activate "<done>" in SmoothLingua work "free-order-owner"
    Then the SmoothLingua widget owner "free-order-owner" should be replaced in the same document
    And the SmoothLingua arrangement "<source>" should be read-only in "<mode>" with headings "<heading>/<bank>/<destination>"
    And the SmoothLingua ordering "<source>" should show "<partial>"
    And SmoothLingua input "1" of "widget-draft" should be editable with value "Unrelated draft"
    And SmoothLingua work "free-order-owner" should have no numeric widget result or praise
    When I remember the rendered SmoothLingua widget owner "free-order-owner"
    And I activate "<redo>" in SmoothLingua work "free-order-owner"
    Then the SmoothLingua widget owner "free-order-owner" should be replaced in the same document
    And "<done>" should be available in SmoothLingua work "free-order-owner"
    And the SmoothLingua arrangement "<source>" should be editable in "<mode>" with headings "<heading>/<bank>/<destination>"
    And the SmoothLingua ordering "<source>" should show "<empty>"
    When I place original SmoothLingua items "<all>" in "<source>"
    And I remember the rendered SmoothLingua widget owner "free-order-owner"
    And I activate "<done>" in SmoothLingua work "free-order-owner"
    Then the SmoothLingua widget owner "free-order-owner" should be replaced in the same document
    And "<redo>" should be available in SmoothLingua work "free-order-owner"
    And the SmoothLingua arrangement "<source>" should be read-only in "<mode>" with headings "<heading>/<bank>/<destination>"
    And the SmoothLingua ordering "<source>" should show "<full>"
    And SmoothLingua input "1" of "widget-draft" should be editable with value "Unrelated draft"
    And SmoothLingua work "free-order-owner" should have no numeric widget result or praise
    When I reload the page
    And I open SmoothLingua work "free-order-owner"
    Then the SmoothLingua arrangement "<source>" should be read-only in "<mode>" with headings "<heading>/<bank>/<destination>"
    And the SmoothLingua ordering "<source>" should show "<full>"
    And SmoothLingua work "free-order-owner" should have no numeric widget result or praise

    Examples:
      | lang | mode      | source        | type           | numbered  | named                     | heading                   | bank           | positions | groups | destination | done   | redo             | empty | placed | returned | partial | all         | full  |
      | en   | positions | free-numbered | Ordering       | Task 1    | Task 2 — Garden groups    | Task 1                    | Unassigned     | Positions | Groups | Positions   | Done   | Redo             | -/-/- | 2/-/-  | -/-/-    | 1/-/-   | 1:1,2:2,3:3 | 1/2/3 |
      | ru   | groups    | free-named    | Упорядочивание | Задание 1 | Задание 2 — Garden groups | Задание 2 — Garden groups | Неразмещённые | Позиции   | Группы | Группы      | Готово | Выполнить заново | -/-   | 1,2/-  | 1/-      | 1/-     | 1:1,2:1,3:2 | 1,2/3 |

  @sl_w03
  Scenario Outline: Question and multifill headings remain separate from their actual inputs and results
    Given the test user "robin" has Moodle profile language "<lang>"
    And the SmoothLingua widget semantics lesson is published in course "CEDAR"
    And I log in as "robin"
    And I choose the Moodle answer editor "Plain text area"
    And I am on the "WIDGETSEMANTICS" "activity" page
    And I open SmoothLingua work "semantic-text"
    And I open SmoothLingua work "question-standalone"
    And I open SmoothLingua work "writing-standalone"
    Then the SmoothLingua document language should be "<lang>"
    And the SmoothLingua question headings in "semantic-text" should match:
      | source            | title            | label              | mark |
      | question-body     |                  | Are they the same? |      |
      | question-fallback |                  | <response>         |      |
      | question-equal    |                  | Which bank?        |      |
      | question-distinct | Last observation | What changed?      |      |
      | question-zero     | 0                | Which count?       |      |
    And the SmoothLingua multifill headings in "semantic-text" should match:
      | source          | title             | fields    | body                         |
      | inline-title    | Complete the pair | 2 inputs  | A / and a /.                 |
      | manual-first    | <task> 2          | textarea  | Record the first observation. |
      | inline-untitled | <task> 3          | 1 input   | An /.                        |
      | manual-title    | Write a note      | textarea  | Record the second observation. |
      | manual-last     | <task> 5          | textarea  | Record the third observation. |
    And the SmoothLingua standalone widgets should use these H4 titles:
      | source              | title               |
      | question-standalone | Standalone question |
      | writing-standalone  | Standalone note     |
    And the SmoothLingua widget icons in "semantic-text" should be:
      | source          | title              | type       |
      | question-body   | Are they the same? | <question> |
      | inline-title    | Complete the pair  | <multifill> |
    When I enter "yes" in input "1" of SmoothLingua node "question-body"
    And I enter "cedar" in input "1" of SmoothLingua node "inline-title"
    And I enter "oak" in input "1" of SmoothLingua node "inline-untitled"
    And I enter "First recorded note" in input "1" of SmoothLingua node "manual-first"
    And I remember the rendered SmoothLingua widget owner "semantic-text"
    And I activate "<done>" in SmoothLingua work "semantic-text"
    Then the SmoothLingua widget owner "semantic-text" should be replaced in the same document
    And SmoothLingua work "semantic-text" should show the score "<score>"
    And SmoothLingua work "semantic-text" should have no perfect result
    And the SmoothLingua question headings in "semantic-text" should match:
      | source            | title            | label              | mark      |
      | question-body     |                  | Are they the same? | <correct> |
      | question-fallback |                  | <response>         |           |
      | question-equal    |                  | Which bank?        |           |
      | question-distinct | Last observation | What changed?      |           |
      | question-zero     | 0                | Which count?       |           |
    And the SmoothLingua multifill headings in "semantic-text" should match:
      | source          | title                               | fields   | body                          |
      | inline-title    | Complete the pair — <partial_fill> | 2 inputs | A / and a /.                  |
      | manual-first    | <task> 2                            | saved    | First recorded note           |
      | inline-untitled | <task> 3 — <exact_fill>             | 1 input  | An /.                         |
      | manual-title    | Write a note                       | saved    | Record the second observation. |
      | manual-last     | <task> 5                           | saved    | Record the third observation. |
    And the SmoothLingua text feedback should match:
      | node            | input | value | mark      |
      | inline-title    | 1     | cedar | <correct> |
      | inline-title    | 2     |       | <missing> |
      | inline-untitled | 1     | oak   | <correct> |
    When I reload the page
    And I open SmoothLingua work "semantic-text"
    Then SmoothLingua work "semantic-text" should show the score "<score>"
    And the SmoothLingua multifill headings in "semantic-text" should match:
      | source          | title                               | fields   | body                          |
      | inline-title    | Complete the pair — <partial_fill> | 2 inputs | A / and a /.                  |
      | manual-first    | <task> 2                            | saved    | First recorded note           |
      | inline-untitled | <task> 3 — <exact_fill>             | 1 input  | An /.                         |
      | manual-title    | Write a note                       | saved    | Record the second observation. |
      | manual-last     | <task> 5                           | saved    | Record the third observation. |
    When I remember the rendered SmoothLingua widget owner "semantic-text"
    And I activate "<redo>" in SmoothLingua work "semantic-text"
    Then the SmoothLingua widget owner "semantic-text" should be replaced in the same document
    And SmoothLingua work "semantic-text" should have no perfect result
    And the SmoothLingua question headings in "semantic-text" should match:
      | source            | title            | label              | mark |
      | question-body     |                  | Are they the same? |      |
      | question-fallback |                  | <response>         |      |
      | question-equal    |                  | Which bank?        |      |
      | question-distinct | Last observation | What changed?      |      |
      | question-zero     | 0                | Which count?       |      |
    And the SmoothLingua multifill headings in "semantic-text" should match:
      | source          | title             | fields    | body                         |
      | inline-title    | Complete the pair | 2 inputs  | A / and a /.                 |
      | manual-first    | <task> 2          | textarea  | Record the first observation. |
      | inline-untitled | <task> 3          | 1 input   | An /.                        |
      | manual-title    | Write a note      | textarea  | Record the second observation. |
      | manual-last     | <task> 5          | textarea  | Record the third observation. |

    When I open SmoothLingua work "semantic-route"
    And I press "River route"
    And I enter "A river draft" in input "1" of SmoothLingua node "river-route-question"
    Then the SmoothLingua question headings in "semantic-route" should match:
      | source               | title | label                          | mark |
      | river-route-question |       | What did you see by the river? |      |
    When I remember the rendered SmoothLingua widget owner "semantic-route"
    And I press "Hill route"
    Then the SmoothLingua widget owner "semantic-route" should be replaced in the same document
    And the SmoothLingua question headings in "semantic-route" should match:
      | source              | title | label                         | mark |
      | hill-route-question |       | What did you see on the hill? |      |
    And "[data-sl-node-source='river-route-question']" "css_element" should not exist
    When I press "River route"
    Then SmoothLingua input "1" of "river-route-question" should be editable with value "A river draft"

    Examples:
      | lang | task    | response | question | multifill            | done   | redo             | correct | missing     | score                   | partial_fill           | exact_fill               |
      | en   | Task    | Response | Question | Fill in the blanks   | Done   | Redo             | Correct | Missing     | 3 of 4 correct (75.00%) | 1 of 2 correct (50.00%) | 1 of 1 correct (100.00%)  |
      | ru   | Задание | Ответ    | Вопрос   | Заполнение пропусков | Готово | Выполнить заново | Верно   | Отсутствует | Верно: 3 из 4 (75,00%)   | Верно: 1 из 2 (50,00%)  | Верно: 1 из 1 (100,00%)   |
