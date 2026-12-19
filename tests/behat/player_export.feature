@mod @mod_smoothlingua @mod_smoothlingua_export @javascript
Feature: Download readable SmoothLingua answers as the current learner
  The selected card and the accepted lesson view determine which final work is included.
  Every reference records the expected file bytes, including the final LF.

  Background:
    Given the following "users" exist:
      | username | firstname | lastname | email             | lang |
      | robin    | Robin     | Reed     | robin@example.com | en   |
      | wren     | Wren      | Wood     | wren@example.com  | en   |
      | jay      | Jay       | Lark     | jay@example.com   | en   |
      | coach    | Taylor    | Finch    | coach@example.com | en   |
    And the following "courses" exist:
      | fullname     | shortname | format | enablecompletion |
      | Course Cedar | EXPORT    | topics | 1                |
    And the following "course enrolments" exist:
      | user  | course | role           |
      | robin | EXPORT | student        |
      | wren  | EXPORT | student        |
      | jay   | EXPORT | student        |
      | coach | EXPORT | editingteacher |
    And the following config values are set as admin:
      | enabled_stores | logstore_standard | tool_log          |
      | buffersize     | 1                 | logstore_standard |

  @e01
  Scenario: Each owner menu exports its own card or the whole authorised lesson
    Given I publish the SmoothLingua export lesson "Cedar notebook" as "CEDAR-TXT" with these pages:
      | page  | id      | parent | type     | label              | value         |
      | field | handout |        | file     | Field handout      | Field material |
      | field | work    |        | task     | Read the field     |               |
      | field | colour  | work   | question | Field colour       | red           |
      | field | solo    |        | textarea | Independent note   | Secret prefill |
      | field | voice   |        | speaking | Discuss the field  |               |
      | field | confirm |        | task     | Confirm fieldwork  |               |
      | notes | note    |        | task     | Make a map         |               |
      | notes | map     | note   | question | Map label          |               |
    And I am on the "CEDAR-TXT" "activity" page logged in as "robin"
    And I observe SmoothLingua answer exports as "robin"
    Then SmoothLingua card "work" should offer export commands "both"
    And SmoothLingua card "solo" should offer export commands "both"
    And SmoothLingua card "colour" should offer export commands "none"
    And SmoothLingua card "voice" should offer export commands "lesson only"
    And SmoothLingua card "confirm" should offer export commands "lesson only"
    And SmoothLingua material "handout" titled "Field handout" should offer no export commands
    And I focus the Moodle action menu for SmoothLingua node "handout"
    And I press the enter key
    And the open SmoothLingua menu should belong only to node "handout" with actions "Show in new tab,Download media"
    And I press the escape key
    When I check the export menu keyboard and accessible names on SmoothLingua card "work"
    And I activate the SmoothLingua "task" export of "work" with "Enter"
    Then the SmoothLingua export should download exactly these UTF-8 bytes:
      """
      Course Cedar → Cedar notebook → Field → Read the field
      Field colour:
      """
    When I open SmoothLingua work "work"
    And I activate the SmoothLingua "lesson" export of "work" with "pointer"
    Then the SmoothLingua export should download exactly these UTF-8 bytes:
      """
      Course Cedar → Cedar notebook → Field → Read the field
      Field colour:

      Course Cedar → Cedar notebook → Field → Independent note
      Independent note:

      Course Cedar → Cedar notebook → Notes → Make a map
      Map label:
      """
    When I enter "red" in input "1" of SmoothLingua node "colour"
    And I activate "Done" in SmoothLingua work "work"
    And SmoothLingua work "work" should be completed
    And I open the SmoothLingua settings drawer
    And I toggle the SmoothLingua lesson setting "hidecompleted"
    Then SmoothLingua node "work" should be hidden
    When I activate the SmoothLingua "lesson" export of "solo" with "Enter"
    Then the SmoothLingua export should download exactly these UTF-8 bytes:
      """
      Course Cedar → Cedar notebook → Field → Read the field
      Field colour: red

      Course Cedar → Cedar notebook → Field → Independent note
      Independent note:

      Course Cedar → Cedar notebook → Notes → Make a map
      Map label:
      """

  @e02
  Scenario: A blank exercise has the current path, precise instructions and empty fields
    Given I publish the SmoothLingua export lesson "Published workbook" as "Page-fallback" with these pages:
      | page     | id          | parent   | type        | label                                          | value                |
      | first    | first-text  |          | text        | First page material                            |                      |
      | second   | cross-page  |          | instruction | Do not inherit this instruction on page three. |                      |
      | untitled | untitledjob |          | task        |                                                |                      |
      | untitled | instruct1   | untitledjob | instruction | Read the card.~LF~~LF~Leave the lines blank. |                      |
      | untitled | instruct2   | untitledjob | instruction | Refer to the earlier material.               |                      |
      | untitled | prompt      | untitledjob | question    | Literal <em> and &amp;                         | PRIVATE_KEY          |
      | untitled | gaps        | untitledjob | inline      | Слово _____{first} и _____{second}.            |                      |
      | untitled | prefilled   | untitledjob | textarea    | Comment                                        | AUTHOR_PREFILL       |
      | untitled | before-solo |          | instruction | Use your own words.                            |                      |
      | untitled | solo        |          | textarea    | Observation                                    | STANDALONE_PREFILL   |
      | untitled | lost        |          | instruction | Do not carry across a material.                |                      |
      | untitled | separator   |          | text        | Intervening passive material                   |                      |
      | untitled | separate    |          | textarea    | Separate observation                           |                      |
      | untitled | foreign     |          | instruction | Do not cross a parent boundary.                |                      |
      | untitled | heading     |          | heading     | Related material                               |                      |
      | untitled | nested      | heading  | textarea    | Nested observation                             | NESTED_PREFILL       |
      | untitled | hidden-pre  |          | instruction | Do not pass a hidden node.                     |                      |
      | untitled | hidden-key  |          | answerKey   | Hidden author key                              |                      |
      | untitled | hidden-next |          | textarea    | Later observation                              | LATER_PREFILL        |
    And the following config values are set as admin:
      | formatstringstriptags | 0 |
    And Cedar export course has the formatted name "<em>Cedar</em> &amp; Pine<br />Field &amp;amp; Fir"
    And I am on the "Page-fallback" "activity" page logged in as "robin"
    And I open the SmoothLingua export page "untitled" of "Page-fallback"
    And I observe SmoothLingua answer exports as "robin"
    When I activate the SmoothLingua "task" export of "untitledjob" with "Enter"
    Then the SmoothLingua export should download exactly these UTF-8 bytes:
      """
      Cedar & Pine Field &amp; Fir → Published workbook → Page 3 → Exercise 1
      Read the card.

      Leave the lines blank.
      Refer to the earlier material.

      Literal <em> and &amp;:
      Слово __ и __.
      Comment:
      """
    When I activate the SmoothLingua "lesson" export of "solo" with "pointer"
    Then the SmoothLingua export should download exactly these UTF-8 bytes:
      """
      Cedar & Pine Field &amp; Fir → Published workbook → Page 3 → Exercise 1
      Read the card.

      Leave the lines blank.
      Refer to the earlier material.

      Literal <em> and &amp;:
      Слово __ и __.
      Comment:

      Cedar & Pine Field &amp; Fir → Published workbook → Page 3 → Observation
      Use your own words.

      Observation:

      Cedar & Pine Field &amp; Fir → Published workbook → Page 3 → Separate observation
      Separate observation:

      Cedar & Pine Field &amp; Fir → Published workbook → Page 3 → Nested observation
      Nested observation:

      Cedar & Pine Field &amp; Fir → Published workbook → Page 3 → Later observation
      Later observation:
      """

  @e03
  Scenario: A partial final submission exports all eight representations and preserves literal bytes
    Given I publish the SmoothLingua export lesson "Widget notebook" as "WIDGETEXPORT" with these pages:
      | page  | id       | parent | type           | label                           | value                                     |
      | field | handout  |        | file           | MATERIAL_MARKER                 | ASSET_MARKER                              |
      | field | all      |        | task           | Readable answers                |                                           |
      | field | intro    | all    | instruction    | Use the field handout.          |                                           |
      | field | prompt   | all    | question       | Your observation                | AUTHOR_KEY_MARKER                         |
      | field | choose   | all    | singleChoice   | Choose one                      | Cedar=Cedar~UNSELECTED_MARKER             |
      | field | select   | all    | multipleChoice |                                 | River=River~River~UNSELECTED_MULTIPLE     |
      | field | pair     | all    | matching       |                                 | Branch=Leaf~Bark=Leaf~Root=Needle / Leaf~Needle |
      | field | number   | all    | numbered       |                                 | Top=1~Bottom=2~NUMBER_BANK_MARKER=3       |
      | field | order    | all    | ordering       |                                 | First=Grove~Second=Grove~BANK_MARKER=Brook / Grove~Brook |
      | field | gaps     | all    | inline         | Кириллица _____{ONE_KEY} + _____{TWO_KEY} + _____{THREE_KEY} |                                           |
      | field | note     | all    | textarea       | Notes                           | PREFILL_MARKER                            |
      | field | solution | all    | answerKey      | SOLUTION_MARKER                 |                                           |
    And I log in as "robin"
    And I choose the Moodle answer editor "Plain text area"
    And I am on the "WIDGETEXPORT" "activity" page
    And I observe SmoothLingua answer exports as "robin"
    And I open SmoothLingua work "all"
    And I enter "0" in input "1" of SmoothLingua node "prompt"
    And I choose option "1" for input "1" of SmoothLingua node "choose"
    And I choose original options "1,2" of SmoothLingua node "select"
    And I choose option "1" for input "1" of SmoothLingua node "pair"
    And I choose option "1" for input "2" of SmoothLingua node "pair"
    And I place original SmoothLingua items "2:2,1:1" in "number"
    And I place original SmoothLingua items "2:1,1:1" in "order"
    And I enter "ответ" in input "1" of SmoothLingua node "gaps"
    And I enter "0" in input "3" of SmoothLingua node "gaps"
    And I fill the SmoothLingua export textarea "note" with these lines and a final LF:
      """
      0 <em> &amp;

      __сохранено__
      """
    And I activate "Done" in SmoothLingua work "all"
    And "Redo" should be available in SmoothLingua work "all"
    And SmoothLingua has "1" submitted attempts for "robin" in activity "WIDGETEXPORT"
    When I activate the SmoothLingua "task" export of "all" with "Enter"
    Then the SmoothLingua export should download exactly these UTF-8 bytes:
      """
      Course Cedar → Widget notebook → Field → Readable answers
      Use the field handout.

      Your observation: 0
      Choose one: Cedar
      3: River; River
      Branch: Leaf
      Bark: Leaf
      Root:
      1: Top
      2: Bottom
      3:
      Grove: Second; First
      Brook:
      Кириллица _ответ_ + __ + _0_
      Notes: 0 <em> &amp;

      __сохранено__~LF~
      """
    When I activate the SmoothLingua "lesson" export of "all" with "pointer"
    Then the SmoothLingua export should download exactly these UTF-8 bytes:
      """
      Course Cedar → Widget notebook → Field → Readable answers
      Use the field handout.

      Your observation: 0
      Choose one: Cedar
      3: River; River
      Branch: Leaf
      Bark: Leaf
      Root:
      1: Top
      2: Bottom
      3:
      Grove: Second; First
      Brook:
      Кириллица _ответ_ + __ + _0_
      Notes: 0 <em> &amp;

      __сохранено__~LF~
      """

  @e04
  Scenario: Redo keeps the previous result until final Done and the same URL returns the new work
    Given the following SmoothLingua lesson "Draft notebook" is published in "EXPORT":
      | id     | parent | type     | title          | answer |
      | owner  |        | task     | Field log      |        |
      | first  | owner  | question | First colour   | red    |
      | second | owner  | question | Second colour  | blue   |
    And I am on the "Draft notebook" "smoothlingua activity" page logged in as "robin"
    And I observe SmoothLingua answer exports as "robin"
    And I open SmoothLingua work "owner"
    And I enter "red" in input "1" of SmoothLingua node "first"
    And I enter "older error" in input "1" of SmoothLingua node "second"
    And I activate "Done" in SmoothLingua work "owner"
    Then SmoothLingua work "owner" should show the score "1 of 2 correct (50.00%)"
    And SmoothLingua work "owner" should be not completed
    And I check the export menu keyboard and accessible names on SmoothLingua card "owner"
    And I copy the SmoothLingua "task" export of "owner" as "original resource"
    When I open the copied SmoothLingua export "original resource"
    Then the SmoothLingua export should download exactly these UTF-8 bytes:
      """
      Course Cedar → Draft notebook → Field → Field log
      First colour: red
      Second colour: older error
      """
    When I activate the SmoothLingua "lesson" export of "owner" with "Enter"
    Then the SmoothLingua export should download exactly these UTF-8 bytes:
      """
      Course Cedar → Draft notebook → Field → Field log
      First colour: red
      Second colour: older error
      """
    When I activate "Redo" in SmoothLingua work "owner"
    And I enter "UNSAVED_DRAFT" in input "1" of SmoothLingua node "first"
    And I check the export menu keyboard and accessible names on SmoothLingua card "owner"
    And I record the SmoothLingua learning state in "Draft notebook"
    And I activate the SmoothLingua "task" export of "owner" with "Enter"
    Then the SmoothLingua export should download exactly these UTF-8 bytes:
      """
      Course Cedar → Draft notebook → Field → Field log
      First colour: red
      Second colour: older error
      """
    And SmoothLingua input "1" of "first" should be editable with value "UNSAVED_DRAFT"
    And the SmoothLingua learning state in "Draft notebook" should match the recorded state
    When I enter "new error" in input "1" of SmoothLingua node "first"
    And I enter "" in input "1" of SmoothLingua node "second"
    And I activate "Done" in SmoothLingua work "owner"
    Then SmoothLingua work "owner" should show the score "0 of 2 correct (0.00%)"
    And SmoothLingua work "owner" should be not completed
    And I check the export menu keyboard and accessible names on SmoothLingua card "owner"
    When I open the copied SmoothLingua export "original resource"
    Then the SmoothLingua export should download exactly these UTF-8 bytes:
      """
      Course Cedar → Draft notebook → Field → Field log
      First colour: new error
      Second colour:
      """

  @e05
  Scenario: Only admitted step structure and finally accepted values are exported
    Given I publish the SmoothLingua export lesson "Staged fieldwork" as "Export-steps" with these pages:
      | page  | id      | parent | type        | label                   | value      |
      | field | staged  |        | task        | Stage log               |            |
      | field | stage1  | staged | step        | First stage title       |            |
      | field | intro   | stage1 | instruction | Complete the fieldwork. |            |
      | field | first   | stage1 | question    | First check             | cedar      |
      | field | stagekey | stage1 | answerKey   | Internal step key       |            |
      | field | stage2  | staged | step        | Last stage title        |            |
      | field | detail  | stage2 | instruction | Record the observation. |            |
      | field | last    | stage2 | textarea    | Observation             | PREFILL    |
    And I log in as "robin"
    And I choose the Moodle answer editor "Plain text area"
    And I am on the "Export-steps" "activity" page
    And I observe SmoothLingua answer exports as "robin"
    And I open SmoothLingua work "staged"
    When I activate the SmoothLingua "task" export of "staged" with "Enter"
    Then the SmoothLingua export should download exactly these UTF-8 bytes:
      """
      Course Cedar → Staged fieldwork → Field → Stage log
      Complete the fieldwork.

      First check:
      """
    When I enter "wrong step draft" in input "1" of SmoothLingua node "first"
    And I activate "Done step" in SmoothLingua work "stage1"
    Then SmoothLingua work "stage1" should show the score "0 of 1 correct (0.00%)"
    And SmoothLingua node "stage2" should be hidden
    When I activate the SmoothLingua "task" export of "staged" with "Enter"
    Then the SmoothLingua export should download exactly these UTF-8 bytes:
      """
      Course Cedar → Staged fieldwork → Field → Stage log
      Complete the fieldwork.

      First check:
      """
    When I activate "Redo step" in SmoothLingua work "stage1"
    And I enter "cedar" in input "1" of SmoothLingua node "first"
    And I activate "Done step" in SmoothLingua work "stage1"
    And I activate "Next step" in SmoothLingua work "stage1"
    And I enter "Only accepted on Done exercise" in input "1" of SmoothLingua node "last"
    And I activate the SmoothLingua "task" export of "staged" with "pointer"
    Then the SmoothLingua export should download exactly these UTF-8 bytes:
      """
      Course Cedar → Staged fieldwork → Field → Stage log
      Complete the fieldwork.
      Record the observation.

      First check:
      Observation:
      """
    When I activate "Done step" in SmoothLingua work "stage2"
    And I activate "Done exercise" in SmoothLingua work "staged"
    And "Redo exercise" should be available in SmoothLingua work "staged"
    And I activate the SmoothLingua "lesson" export of "staged" with "Enter"
    Then the SmoothLingua export should download exactly these UTF-8 bytes:
      """
      Course Cedar → Staged fieldwork → Field → Stage log
      Complete the fieldwork.
      Record the observation.

      First check: cedar
      Observation: Only accepted on Done exercise
      """

  @e06
  Scenario: Redo preserves a proven step with fields while the visible first step has only instructions
    Given I publish the SmoothLingua export lesson "Hidden step work" as "Second-step" with these pages:
      | page  | id      | parent | type        | label                    | value |
      | field | owner   |        | task        | Later answers            |       |
      | field | start   | owner  | step        | Start reading            |       |
      | field | notice  | start  | instruction | Read before responding.  |       |
      | field | finish  | owner  | step        | Respond                  |       |
      | field | field   | finish | question    | Later observation        |       |
    And I am on the "Second-step" "activity" page logged in as "robin"
    And I observe SmoothLingua answer exports as "robin"
    And I open SmoothLingua work "owner"
    Then SmoothLingua card "owner" should offer export commands "lesson only"
    When I activate "Done step" in SmoothLingua work "start"
    Then SmoothLingua card "owner" should offer export commands "both"
    And I enter "Older final note" in input "1" of SmoothLingua node "field"
    And I activate "Done step" in SmoothLingua work "finish"
    And I activate "Done exercise" in SmoothLingua work "owner"
    And I activate "Redo exercise" in SmoothLingua work "owner"
    And SmoothLingua node "field" should be hidden
    And SmoothLingua card "owner" should offer export commands "both"
    When I activate the SmoothLingua "task" export of "owner" with "Enter"
    Then the SmoothLingua export should download exactly these UTF-8 bytes:
      """
      Course Cedar → Hidden step work → Field → Later answers
      Read before responding.

      Later observation: Older final note
      """
    When I activate the SmoothLingua "lesson" export of "owner" with "pointer"
    Then the SmoothLingua export should download exactly these UTF-8 bytes:
      """
      Course Cedar → Hidden step work → Field → Later answers
      Read before responding.

      Later observation: Older final note
      """
    When I activate "Done step" in SmoothLingua work "start"
    And I enter "New final note" in input "1" of SmoothLingua node "field"
    And I activate "Done step" in SmoothLingua work "finish"
    And I activate "Done exercise" in SmoothLingua work "owner"
    And "Redo exercise" should be available in SmoothLingua work "owner"
    And I activate the SmoothLingua "task" export of "owner" with "Enter"
    Then the SmoothLingua export should download exactly these UTF-8 bytes:
      """
      Course Cedar → Hidden step work → Field → Later answers
      Read before responding.

      Later observation: New final note
      """

  @e07
  Scenario: The task uses its own free choice and the lesson includes both free branches
    Given I publish the SmoothLingua export lesson "Free route notebook" as "Free-export" with these pages:
      | page  | id          | parent     | type     | label               | value |
      | field | free-owner  |            | task     | Chosen walk         |       |
      | field | free-tabs   | free-owner | variants | Walks               |       |
      | field | east        | free-tabs  | variant  | East trail          |       |
      | field | east-q      | east       | question | East note           |       |
      | field | west        | free-tabs  | variant  | West trail          |       |
      | field | west-q      | west       | question | West note           |       |
      | field | other-owner |            | task     | Other walk          |       |
      | field | other-tabs  | other-owner| variants | Other walks         |       |
      | field | other-west  | other-tabs | variant  | Coastal trail       |       |
      | field | coastal-q   | other-west | question | Coast note          |       |
    And I am on the "Free-export" "activity" page logged in as "robin"
    And I observe SmoothLingua answer exports as "robin"
    And I open SmoothLingua work "free-owner"
    And I press "East trail"
    And I enter "EAST_DRAFT" in input "1" of SmoothLingua node "east-q"
    When I activate the SmoothLingua "task" export of "free-owner" with "Enter"
    Then the SmoothLingua export should download exactly these UTF-8 bytes:
      """
      Course Cedar → Free route notebook → Field → Chosen walk
      East note:
      """
    When I activate the SmoothLingua "lesson" export of "free-owner" with "pointer"
    Then the SmoothLingua export should download exactly these UTF-8 bytes:
      """
      Course Cedar → Free route notebook → Field → Chosen walk
      East note:
      West note:

      Course Cedar → Free route notebook → Field → Other walk
      Coast note:
      """
    When I press "West trail"
    And I enter "WEST_DRAFT" in input "1" of SmoothLingua node "west-q"
    And I copy the SmoothLingua "task" export of "free-owner" as "west task"
    And I activate the SmoothLingua "task" export of "free-owner" with "Enter"
    Then the SmoothLingua export should download exactly these UTF-8 bytes:
      """
      Course Cedar → Free route notebook → Field → Chosen walk
      West note:
      """
    When I activate the SmoothLingua "lesson" export of "free-owner" with "pointer"
    Then the SmoothLingua export should download exactly these UTF-8 bytes:
      """
      Course Cedar → Free route notebook → Field → Chosen walk
      East note:
      West note:

      Course Cedar → Free route notebook → Field → Other walk
      Coast note:
      """
    When I open copied SmoothLingua export "west task" without a local selection
    Then the SmoothLingua export should download exactly these UTF-8 bytes:
      """
      Course Cedar → Free route notebook → Field → Chosen walk
      East note:
      West note:
      """
    When I open copied SmoothLingua export "west task" with change "free=foreign-pair" and verify "denied" with "This action is unavailable in your current lesson view."

  @e08
  Scenario: A managed branch change updates both a new card and the original sibling menu
    Given the SmoothLingua managed export fixture is configured for "different branches"
    And I am on the "Managed export" "activity" page logged in as "robin"
    And I observe SmoothLingua answer exports as "robin"
    And I choose the SmoothLingua composition "Pair A"
    And I open SmoothLingua work "sibling"
    And I press "East notebook"
    And I remember the live SmoothLingua export menu of "sibling"
    When I activate the SmoothLingua "lesson" export of "north-owner" with "Enter"
    Then the SmoothLingua export should download exactly these UTF-8 bytes:
      """
      Course Cedar → Managed notes → Field → North exercise
      North answer:

      Course Cedar → Managed notes → Field → Independent notebook
      East note:
      West note:

      Course Cedar → Managed notes → Notes → Shared reflection
      Reflection:
      """
    When I choose the SmoothLingua composition "Pair B"
    Then I should see "South exercise"
    And I should not see "North exercise"
    And SmoothLingua export menu "sibling" should still be mounted with "either" nonce
    And I check the export menu keyboard and accessible names on SmoothLingua card "sibling"
    And I check the export menu keyboard and accessible names on SmoothLingua card "south-owner"
    When I activate the SmoothLingua "task" export of "south-owner" with "Enter"
    Then the SmoothLingua export should download exactly these UTF-8 bytes:
      """
      Course Cedar → Managed notes → Field → South exercise
      South answer:
      """
    When I activate the SmoothLingua "task" export of "sibling" with "pointer"
    Then the SmoothLingua export should download exactly these UTF-8 bytes:
      """
      Course Cedar → Managed notes → Field → Independent notebook
      East note:
      """
    When I activate the SmoothLingua "lesson" export of "south-owner" with "Enter"
    Then the SmoothLingua export should download exactly these UTF-8 bytes:
      """
      Course Cedar → Managed notes → Field → South exercise
      South answer:

      Course Cedar → Managed notes → Field → Independent notebook
      East note:
      West note:

      Course Cedar → Managed notes → Notes → Shared reflection
      Reflection:
      """
    When I activate the SmoothLingua "lesson" export of "sibling" with "pointer"
    Then the SmoothLingua export should download exactly these UTF-8 bytes:
      """
      Course Cedar → Managed notes → Field → South exercise
      South answer:

      Course Cedar → Managed notes → Field → Independent notebook
      East note:
      West note:

      Course Cedar → Managed notes → Notes → Shared reflection
      Reflection:
      """
    And SmoothLingua material "audio" titled "Field recording" should offer no export commands
    And I open the SmoothLingua material for node "audio"
    And I focus the Moodle action menu for SmoothLingua node "audio"
    And I press the enter key
    And the open SmoothLingua menu should belong only to node "audio" with actions "Show in new tab,Download media,Start from beginning"
    And I press the escape key
    And I start playback using the stock player on SmoothLingua node "audio"

  @e09
  Scenario: Composition and pass changes update the preserved link and isolate accepted work
    Given the SmoothLingua managed export fixture is configured for "one shared branch"
    And I am on the "Managed export" "activity" page logged in as "robin"
    And I observe SmoothLingua answer exports as "robin"
    And I choose the SmoothLingua composition "Pair A"
    And I submit "red" in SmoothLingua branch work "1"
    And I copy the SmoothLingua "task" export of "north-owner" as "first pass"
    When I open the copied SmoothLingua export "first pass"
    Then the SmoothLingua export should download exactly these UTF-8 bytes:
      """
      Course Cedar → Managed notes → Field → North exercise
      North answer: red
      """
    When I open SmoothLingua work "sibling"
    And I press "East notebook"
    And I remember the live SmoothLingua export menu of "sibling"
    And I choose the SmoothLingua composition "Pair B"
    Then SmoothLingua export menu "sibling" should still be mounted with "a new" nonce
    When I submit "PAIR_B" in SmoothLingua branch work "1"
    And I activate the SmoothLingua "task" export of "north-owner" with "Enter"
    Then the SmoothLingua export should download exactly these UTF-8 bytes:
      """
      Course Cedar → Managed notes → Field → North exercise
      North answer: PAIR_B
      """
    When I activate the SmoothLingua "task" export of "sibling" with "pointer"
    Then the SmoothLingua export should download exactly these UTF-8 bytes:
      """
      Course Cedar → Managed notes → Field → Independent notebook
      East note:
      """
    When I activate the SmoothLingua "lesson" export of "north-owner" with "Enter"
    Then the SmoothLingua export should download exactly these UTF-8 bytes:
      """
      Course Cedar → Managed notes → Field → North exercise
      North answer: PAIR_B

      Course Cedar → Managed notes → Field → Independent notebook
      East note:
      West note:

      Course Cedar → Managed notes → Notes → Shared reflection
      Reflection:
      """
    When I activate the SmoothLingua "lesson" export of "sibling" with "pointer"
    Then the SmoothLingua export should download exactly these UTF-8 bytes:
      """
      Course Cedar → Managed notes → Field → North exercise
      North answer: PAIR_B

      Course Cedar → Managed notes → Field → Independent notebook
      East note:
      West note:

      Course Cedar → Managed notes → Notes → Shared reflection
      Reflection:
      """
    When I open the same SmoothLingua activity in a separate Moodle session for "wren"
    And I open the SmoothLingua export page "field" of "Managed export"
    And I choose the SmoothLingua composition "Pair A"
    And I submit "blue" for export in SmoothLingua branch work "1" owned by "south-owner" using node "south-q"
    And I return to the "first" SmoothLingua learner session
    And I choose the SmoothLingua composition "Pair A"
    And I confirm SmoothLingua swap for "Pair A" with "pointer"
    And I return to the "second" SmoothLingua learner session
    And I reload the page
    And I confirm SmoothLingua swap for "Pair A" with "pointer"
    And I return to the "first" SmoothLingua learner session
    And I open copied SmoothLingua export "first pass" and verify "stale" with "Open the lesson again"
    And I choose the SmoothLingua composition "Pair A"
    And the SmoothLingua composition "Pair A" should show pass "2" as "incomplete"
    And I activate the SmoothLingua "task" export of "south-owner" with "Enter"
    Then the SmoothLingua export should download exactly these UTF-8 bytes:
      """
      Course Cedar → Managed notes → Field → South exercise
      South answer:
      """
    When I submit "blue" for export in SmoothLingua branch work "1" owned by "south-owner" using node "south-q"
    And I activate the SmoothLingua "task" export of "south-owner" with "pointer"
    Then the SmoothLingua export should download exactly these UTF-8 bytes:
      """
      Course Cedar → Managed notes → Field → South exercise
      South answer: blue
      """

  @e10
  Scenario: A new publication supplies current keys and saved instance labels from the old work
    Given I publish the SmoothLingua export lesson "Before revision" as "Revised-export" with these pages:
      | page  | id    | parent | type           | label              | value                                                    |
      | field | owner |        | task           | Previous exercise  |                                                          |
      | field | pick  | owner  | multipleChoice | Previous selection | River=River~River~OLD_UNSELECTED                         |
      | field | pair  | owner  | matching       |                    | Previous item=Gull~Previous missing=Gull / Gull~Old bank  |
      | field | place | owner  | ordering       |                    | Old oak=Old grove~Old pine=Old grove / Old grove~Old bank |
    And I am on the "Revised-export" "activity" page logged in as "robin"
    And I observe SmoothLingua answer exports as "robin"
    And I open SmoothLingua work "owner"
    And I choose original options "1,2" of SmoothLingua node "pick"
    And I choose option "1" for input "1" of SmoothLingua node "pair"
    And I place original SmoothLingua items "2:1,1:1" in "place"
    And I activate "Done" in SmoothLingua work "owner"
    And "Redo" should be available in SmoothLingua work "owner"
    And I copy the SmoothLingua "task" export of "owner" as "old publication"
    When I open the copied SmoothLingua export "old publication"
    Then the SmoothLingua export should download exactly these UTF-8 bytes:
      """
      Course Cedar → Before revision → Field → Previous exercise
      Previous selection: River; River
      Previous item: Gull
      Previous missing:
      Old grove: Old pine; Old oak
      Old bank:
      """
    Given I publish the SmoothLingua export lesson "After revision" as "Revised-export" with these pages:
      | page  | id    | parent | type           | label              | value                                                    |
      | field | owner |        | task           | Current exercise   |                                                          |
      | field | pick  | owner  | multipleChoice | Current selection  | Creek=Creek~Stream~NEW_UNSELECTED                         |
      | field | pair  | owner  | matching       |                    | Current item=Egret~Current missing=Egret / Egret~New bank |
      | field | place | owner  | ordering       |                    | New oak=Current grove~New pine=Current grove / Current grove~Current bank |
    When I open copied SmoothLingua export "old publication" and verify "stale" with "Open the lesson again"
    And I activate the SmoothLingua "task" export of "owner" with "Enter"
    Then the SmoothLingua export should download exactly these UTF-8 bytes:
      """
      Course Cedar → After revision → Field → Current exercise
      Current selection: River; River
      Current item: Gull
      Current missing:
      Current grove: Old pine; Old oak
      Current bank:
      """

  @e11
  Scenario: Learners can export their own work, while foreign and inaccessible views are refused
    Given the following SmoothLingua lesson "Private notebooks" is published in "EXPORT":
      | id            | parent        | type     | title                | answer | page  |
      | owner         |               | task     | My exercise          |        | field |
      | prompt        | owner         | question | My note              |        | field |
      | closed        | owner         | answerKey| Closed author key    |        | field |
      | private-owner | closed        | task     | Private answer card  |        | field |
      | private-q     | private-owner | question | PRIVATE_RESPONSE     |        | field |
    And SmoothLingua export lesson "Private notebooks" allows guest view
    And I am on the "Private notebooks" "smoothlingua activity" page logged in as "robin"
    And I observe SmoothLingua answer exports as "robin"
    And I open SmoothLingua work "owner"
    And I enter "Robin's comment" in input "1" of SmoothLingua node "prompt"
    And I activate "Done" in SmoothLingua work "owner"
    And "Redo" should be available in SmoothLingua work "owner"
    And I copy the SmoothLingua "task" export of "owner" as "own"
    When I open the copied SmoothLingua export "own"
    Then the SmoothLingua export should download exactly these UTF-8 bytes:
      """
      Course Cedar → Private notebooks → Field → My exercise
      My note: Robin's comment
      """
    When I open the same SmoothLingua activity in a separate Moodle session for "wren"
    And I observe SmoothLingua answer exports as "wren"
    And I open SmoothLingua work "owner"
    And I enter "Wren's comment" in input "1" of SmoothLingua node "prompt"
    And I activate "Done" in SmoothLingua work "owner"
    And "Redo" should be available in SmoothLingua work "owner"
    And I copy the SmoothLingua "task" export of "owner" as "wren own"
    And I activate the SmoothLingua "task" export of "owner" with "Enter"
    Then the SmoothLingua export should download exactly these UTF-8 bytes:
      """
      Course Cedar → Private notebooks → Field → My exercise
      My note: Wren's comment
      """
    When I open copied SmoothLingua export "own" and verify "stale" with "Open the lesson again"
    And I open copied SmoothLingua export "wren own" with change "ownerid=hidden-owner" and verify "denied" with "unavailable"
    And I return to the "first" SmoothLingua learner session
    And I observe SmoothLingua answer exports as "robin"
    And the SmoothLingua export learner "robin" loses submit access
    And I open copied SmoothLingua export "own" and verify "denied" with "unavailable"
    And I log out
    And I am on the "Private notebooks" "smoothlingua activity" page logged in as "coach"
    Then I should see "My exercise"
    And SmoothLingua card "owner" should offer export commands "none"
    When I log out
    And I am on the "Private notebooks" "smoothlingua activity" page logged in as "guest"
    Then I should see "My exercise"
    And I open SmoothLingua work "owner"
    And "Done" should be unavailable in SmoothLingua work "owner"
    And SmoothLingua card "owner" should offer export commands "none"

  @e12
  Scenario Outline: A recognised module rejects extra parameters and invalid request shapes
    Given the following SmoothLingua lesson "Request notebook" is published in "EXPORT":
      | id     | parent | type     | title     | answer |
      | owner  |        | task     | My card   |        |
      | prompt | owner  | question | My prompt |        |
    And I am on the "Request notebook" "smoothlingua activity" page logged in as "robin"
    And I observe SmoothLingua answer exports as "robin"
    And I copy the SmoothLingua "<scope>" export of "owner" as "original"
    When I open the copied SmoothLingua export "original"
    Then the SmoothLingua export should download exactly these UTF-8 bytes:
      """
      Course Cedar → Request notebook → Field → My card
      My prompt:
      """
    When I open copied SmoothLingua export "original" with change "<change>" and verify "invalid" with "Invalid request"
    Then I should see "My card"

    Examples:
      | scope  | change              |
      | task   | userid=foreign-user |
      | task   | attemptid=1         |
      | task   | assignment=1.2      |
      | task   | variant=1.2         |
      | task   | scope=other         |
      | lesson | ownerid=1           |
      | lesson | free=1.2            |
      | task   | ownerid=remove      |
      | task   | ownerid=array       |
      | task   | ownerid=01          |
      | task   | POST                |

  @e13
  Scenario: An authorised lesson without any answer fields shows the empty selection and returns to the lesson
    Given I publish the SmoothLingua export lesson "Theory notes" as "Empty-export" with these pages:
      | page  | id      | parent | type        | label                | value         |
      | field | audio   |        | file        | Passive field guide  | Field notes   |
      | field | speak   |        | speaking    | Discuss the guide    |               |
      | field | confirm |        | task        | Confirm reading      |               |
      | field | notes   | confirm| instruction | Read the field notes |               |
    And I am on the "Empty-export" "activity" page logged in as "robin"
    And I observe SmoothLingua answer exports as "robin"
    Then SmoothLingua card "speak" should offer export commands "lesson only"
    And SmoothLingua card "confirm" should offer export commands "lesson only"
    And SmoothLingua material "audio" titled "Passive field guide" should offer no export commands
    When I activate the SmoothLingua lesson export of "confirm" and verify the empty selection
    Then I should see "Confirm reading"

  @e14
  Scenario: A technical failure in the accepted publication is reported safely and can recover
    Given the following SmoothLingua lesson "Recovery notebook" is published in "EXPORT":
      | id     | parent | type     | title       | answer |
      | owner  |        | task     | My recovery |        |
      | prompt | owner  | question | Field note  |        |
    And I am on the "Recovery notebook" "smoothlingua activity" page logged in as "robin"
    And I observe SmoothLingua answer exports as "robin"
    And I copy the SmoothLingua "task" export of "owner" as "before failure"
    When I open the copied SmoothLingua export "before failure"
    Then the SmoothLingua export should download exactly these UTF-8 bytes:
      """
      Course Cedar → Recovery notebook → Field → My recovery
      Field note:
      """
    When I verify the recoverable read failure for the copied SmoothLingua export
    Then I should see "My recovery"
    When I activate the SmoothLingua "task" export of "owner" with "Enter"
    Then the SmoothLingua export should download exactly these UTF-8 bytes:
      """
      Course Cedar → Recovery notebook → Field → My recovery
      Field note:
      """

  @sl_f01
  Scenario Outline: The real task and lesson downloads preserve the accepted editor answer as exact UTF-8
    Given the following config values are set as admin:
      | texteditors | tiny,textarea |
    And the following "users" exist:
      | username | firstname | lastname | lang     |
      | editor   | Alex      | Reader   | <locale> |
    And the following "course enrolments" exist:
      | user   | course | role    |
      | editor | EXPORT | student |
    And I publish the SmoothLingua export lesson "Export journal" as "Editor-export" with these pages:
      | page  | id          | parent       | type     | label         | value       |
      | field | journal     |              | task     | Journal       |             |
      | field | entry       | journal      | textarea | Entry         | Author seed |
      | field | topic       | journal      | question | Topic         |             |
      | notes | second      |              | task     | Map notebook  |             |
      | notes | colour      | second       | question | Map colour    |             |
    And I log in as "wren"
    And I choose the Moodle answer editor "Plain text area"
    And I am on the "Editor-export" "activity" page
    And I open SmoothLingua work "journal"
    And I enter "Someone else's answer" in input "1" of SmoothLingua node "topic"
    And I activate "Done" in SmoothLingua work "journal"
    And "Redo" should be available in SmoothLingua work "journal"
    And I log out
    And I log in as "editor"
    And I choose the Moodle answer editor "<editor>"
    And I am on the "Editor-export" "activity" page
    And "html[lang='<locale>']" "css_element" should exist
    And I observe SmoothLingua answer exports as "editor"
    And I open SmoothLingua work "journal"
    When I enter "0" in input "1" of SmoothLingua node "topic"
    And I write the "<editor>" SmoothLingua answer in node "entry"
    And I submit the SmoothLingua editor work "journal" using "submit"
    Then SmoothLingua node "entry" should render the accepted "<editor>" answer
    When I activate the SmoothLingua "task" export of "journal" with "Enter"
    Then the SmoothLingua export should download exactly these UTF-8 bytes:
      """
      Course Cedar → Export journal → Field → Journal
      Entry: <bytes>
      Topic: 0
      """
    When I submit the SmoothLingua editor work "journal" using "redo"
    And I replace the SmoothLingua answer in node "entry" with:
      """
      Unsaved field note
      """
    And I activate the SmoothLingua "lesson" export of "journal" with "pointer"
    Then the SmoothLingua export should download exactly these UTF-8 bytes:
      """
      Course Cedar → Export journal → Field → Journal
      Entry: <bytes>
      Topic: 0

      Course Cedar → Export journal → Notes → Map notebook
      Map colour:
      """
    When I reload the page
    And I open the latest SmoothLingua answer history for "journal"
    Then the SmoothLingua history should render the "<editor>" answer
    When I am on the "Editor-export" "activity" page
    And I activate the SmoothLingua "task" export of "journal" with "pointer"
    Then the SmoothLingua export should download exactly these UTF-8 bytes:
      """
      Course Cedar → Export journal → Field → Journal
      Entry: <bytes>
      Topic: 0
      """
    When I activate the SmoothLingua "lesson" export of "journal" with "Enter"
    Then the SmoothLingua export should download exactly these UTF-8 bytes:
      """
      Course Cedar → Export journal → Field → Journal
      Entry: <bytes>
      Topic: 0

      Course Cedar → Export journal → Notes → Map notebook
      Map colour:
      """

    Examples:
      | editor          | locale | bytes                                                                                     |
      | TinyMCE         | ru     | Первая строка <_& "цитата"~LF~~LF~Second paragraph~LF~~LF~~TAB~* List item |
      | Plain text area | en     | Первая строка <_& "цитата"~LF~~LF~Second paragraph~LF~List item          |

  @sl_f02
  Scenario: Export after a new attempt uses the selected branch and rejects foreign or revoked links
    Given the following config values are set as admin:
      | texteditors | tiny,textarea |
    And I publish the SmoothLingua export lesson "Branch journal" as "Branch-export" with these pages:
      | page  | id            | parent       | type      | label              | value       |
      | field | owner         |              | task      | Route notes        |             |
      | field | trails        | owner         | variants  | Trails             |             |
      | field | east          | trails        | variant   | East trail         |             |
      | field | east-entry    | east          | textarea  | East entry         | East seed   |
      | field | west          | trails        | variant   | West trail         |             |
      | field | west-entry    | west          | textarea  | West entry         | West seed   |
      | field | closed        | owner         | answerKey | Closed note        |             |
      | field | private-owner | closed        | task      | Private answer card|             |
      | field | private-q     | private-owner | question  | PRIVATE_RESPONSE   |             |
    And I publish the SmoothLingua export lesson "Other export module" as "Other-export" with these pages:
      | page  | id    | parent | type     | label           | value  |
      | field | owner |        | task     | Other owner     |        |
      | field | q     | owner  | question | Other prompt    |        |
    And I log in as "robin"
    And I choose the Moodle answer editor "TinyMCE"
    And I am on the "Branch-export" "activity" page
    And I observe SmoothLingua answer exports as "robin"
    And I open SmoothLingua work "owner"
    And I press "East trail"
    And I write a formatted SmoothLingua answer in node "east-entry"
    And I activate "Done" in SmoothLingua work "owner"
    And "Redo" should be available in SmoothLingua work "owner"
    When I activate the SmoothLingua "task" export of "owner" with "Enter"
    Then the SmoothLingua export should download exactly these UTF-8 bytes:
      """
      Course Cedar → Branch journal → Field → Route notes
      East entry: Первая строка <_& "цитата"

      Second paragraph

      ~TAB~* List item
      """
    When I choose the Moodle answer editor "Plain text area"
    And I am on the "Branch-export" "activity" page
    And I open SmoothLingua work "owner"
    And I activate "Redo" in SmoothLingua work "owner"
    And I press "West trail"
    And I replace the SmoothLingua answer in node "west-entry" with:
      """
      Новый запад <_&
      Second west line
      """
    And I activate "Done" in SmoothLingua work "owner"
    And "Redo" should be available in SmoothLingua work "owner"
    And I copy the SmoothLingua "task" export of "owner" as "own"
    And I activate the SmoothLingua "task" export of "owner" with "pointer"
    Then the SmoothLingua export should download exactly these UTF-8 bytes:
      """
      Course Cedar → Branch journal → Field → Route notes
      West entry: Новый запад <_&
      Second west line
      """
    When I open copied SmoothLingua export "own" with change "ownerid=hidden-owner" and verify "denied" with "unavailable"
    And I open copied SmoothLingua export "own" with change "id=alternate-module" and verify "stale" with "Open the lesson again"
    And I open the same SmoothLingua activity in a separate Moodle session for "wren"
    And I observe SmoothLingua answer exports as "wren"
    And I open copied SmoothLingua export "own" and verify "stale" with "Open the lesson again"
    And I return to the "first" SmoothLingua learner session
    And I observe SmoothLingua answer exports as "robin"
    And the SmoothLingua export learner "robin" loses submit access
    And I open copied SmoothLingua export "own" and verify "denied" with "unavailable"
