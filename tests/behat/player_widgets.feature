@mod @mod_smoothlingua @javascript
Feature: Practise with local SmoothLingua fields and read my recorded work
  As an enrolled learner
  I want to type in the author's text, make choices and arrange items using the keyboard
  So that I can explore an exercise and distinguish my current draft from an earlier response

  # Publish real course content. Copy the original L004 u7in-n053 node including its six physical lines,
  # empty flags and seven marked gaps into Sound practice. Prepare it using the ordinary importer.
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

  Scenario Outline: Seven inline fields keep the original sounds, spacing and reading order
    Given I am on the "CEDAR" "course" page logged in as "robin"
    And I follow "Field notebook"
    And I change the viewport size to "<viewport>" without runtime scaling
    And I record the SmoothLingua learning state in "Field notebook"
    And I press "Sound practice"
    And I start observing SmoothLingua widget actions
    # Compare exact DOM text nodes interleaved with native inputs. [n] denotes the nth input, never visible text.
    Then the SmoothLingua inline phrase in "Sound practice" should read exactly:
      """
      1. (day) J, [1], A, K
      2. (hi) I, [2]
      3. (we) T, [3], B, D, E, G, P, V
      4. (ten) N, L, [4], M, S, X, [5]
      5. (car) [6]
      6. (no) [7]
      """
    # Inspect label associations, name/description in AX and adjacent hidden text, title, placeholder and ARIA.
    # The exact surrounding text must stay readable, including when tabbing backwards.
    And each SmoothLingua inline field in "Sound practice" should be an empty native textbox with just its surrounding phrase
    And the SmoothLingua inline fields in "Sound practice" should measure 12ch wherever space allows and stay within the container
    And the learner should be able to tab through all "7" SmoothLingua inline fields in "Sound practice" in both directions
    When I type "Longer than twelve characters" in SmoothLingua gap "5" of "Sound practice"
    And I press the tab key
    Then SmoothLingua gap "5" of "Sound practice" should contain "Longer than twelve characters"
    And SmoothLingua gap "6" of "Sound practice" should contain ""
    And the SmoothLingua native edit trace should have no typing notices and one polite notice after change
    And I press "Sound practice"
    And I press "Sound practice"
    And SmoothLingua gap "5" of "Sound practice" should contain "Longer than twelve characters"
    And the SmoothLingua widget actions should have made no learning writes or persistent drafts
    And I reload the page
    And I press "Sound practice"
    And SmoothLingua gap "5" of "Sound practice" should contain ""
    And the SmoothLingua learning state in "Field notebook" should match the recorded state

    Examples:
      | viewport |
      | 1280x900 |
      | 320x720  |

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
    When I operate the SmoothLingua ordering in "Numbered places" by keyboard:
      | control              | key    |
      | Oak                  | Enter  |
      | Oak                  | Space  |
      | Ash                  | Space  |
      | Move to Position 1   | Escape |
      | Oak                  | Space  |
      | Ash                  | Enter  |
      | Move to Position 2   | Enter  |
      | Oak                  | Space  |
      | Move to Position 2   | Space  |
      | Ash                  | Space  |
      | Move to Position 1   | Enter  |
      | Ash                  | Enter  |
      | Move to Position 2   | Space  |
      | Ash                  | Space  |
      | Move to Position 2   | Enter  |
      | Ash                  | Enter  |
      | Return to Unassigned | Space  |
      | Oak                  | Space  |
      | Reset positions      | Enter  |
      | Reset positions      | Space  |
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
    When I operate the SmoothLingua ordering in "Named groups" by keyboard:
      | control              | key   |
      | Leaf (item 1)        | Enter |
      | Move to 2            | Space |
      | Leaf (item 2)        | Space |
      | Move to 2            | Enter |
      | Leaf (item 2)        | Enter |
      | Move to 1            | Enter |
      | Leaf (item 2)        | Enter |
      | Return to Unassigned | Enter |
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
    Given the SmoothLingua widget lesson "Field notebook" has these recorded responses:
      | learner | exercise        | attempt        | input | text               | mark  | correct | total | completed |
      | robin   | Recorded sounds | older accepted | 2     | Old answer marker  | true  | 1       | 2     | 1         |
      | robin   | Recorded sounds | last accepted  | 1     | First saved        | true  | 1       | 2     | 1         |
      | robin   | Recorded sounds | last accepted  | 3     | Third saved        | false | 1       | 2     | 1         |
      | robin   | Recorded sounds | newer draft    | 2     | Unsubmitted marker | NULL  | NULL    | NULL  | 0         |
      | wren    | Recorded sounds | last accepted  | 2     | Other owner marker | true  | 1       | 1     | 1         |
      | robin   | Manual report   | last accepted  | 1     | Manual observation | NULL  | 0       | 0     | 0         |
      | robin   | Unknown report  | last accepted  | 1     | Unchecked note     | NULL  | NULL    | NULL  | 0         |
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
    Then the SmoothLingua task "New home" should show one separate saved response for input "1" with text "Old notebook entry" from "old-home"
    And every current SmoothLingua field in "New home" should be read-only and omit "Old notebook entry"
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

  Scenario: An older publication renders its ordinary text and isolates an invalid checkable sibling
    # Retain the actual older format and imported checkable flags. The three bodies contain, respectively,
    # an escaped literal and a completed chain, two valid chains, and a checkable plain marker with no chain.
    Given the SmoothLingua widget lesson "Field notebook" has a legacy page with plain, inline and malformed blanks
    And I record the SmoothLingua learning state in "Field notebook"
    When I am on the "widgetlab" "activity" page logged in as "robin"
    And I press "Legacy journal"
    And I press "Legacy inline"
    And I press "Broken blanks"
    Then the SmoothLingua native textarea in "Legacy journal" should contain exactly:
      """
      _____ {literal} _____
      """
    And the SmoothLingua inline phrase in "Legacy inline" should read exactly:
      """
      First [1] then [2].
      """
    And I should see "The fields for this exercise could not be displayed." in the "//*[@data-sl-entry='exercise'][.//button[contains(.,'Broken blanks')]]" "xpath_element"
    And the authenticated SmoothLingua document and player data should omit:
      | LEGACY-KEY-ONE |
      | LEGACY-KEY-TWO |
    And the SmoothLingua learning state in "Field notebook" should match the recorded state

  Scenario: A saved erroneous choice and a saved group placement use their original instance numbers
    # Both checkbox labels are Leaf. Both item labels are Seed. Positions are 2, 1 in that authored order.
    # No extra group/placement marks are available from the legacy tables. Position 1 here means index, not label.
    Given the SmoothLingua widget lesson "Field notebook" has these accepted choices and placements for "robin":
      | exercise       | type           | input | choice | place | itemlabel | choicelabel | mark  | correct | total |
      | Recorded check | multipleChoice | 1     | 2      |       |           | Leaf        | false | 0       | 1     |
      | Recorded group | ordering       | 2     | 1      | 1     | Seed      | 2           | NULL  | NULL    | NULL  |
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
