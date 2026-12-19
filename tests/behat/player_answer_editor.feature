@mod_smoothlingua @mod_smoothlingua_answer_editor @javascript
Feature: A learner edits and revisits SmoothLingua written answers in the selected Moodle editor

  Background:
    Given the following config values are set as admin:
      | texteditors | tiny,textarea |
    And the following "courses" exist:
      | fullname          | shortname |
      | Editor workshop   | EDIT      |
    And the following "users" exist:
      | username | firstname | lastname  |
      | robin    | Robin     | Reed      |
      | peer     | Quinn     | Bell      |
      | coach    | Terry     | Mentor    |
      | outsider | Ellis     | Visitor   |
    And the following "course enrolments" exist:
      | user  | course | role           |
      | robin | EDIT   | student        |
      | peer  | EDIT   | student        |
      | coach | EDIT   | editingteacher |
    And the SmoothLingua submission fixture "answer-editor" is published as "Editor notebook" in course "EDIT"

  @sl_e01
  Scenario Outline: The Moodle editor preserves literals, authors a response and shows the accepted work safely
    Given the following "users" exist:
      | username | firstname | lastname | lang     |
      | learner  | Alex      | Learner  | <locale> |
    And the following "course enrolments" exist:
      | user    | course | role    |
      | learner | EDIT   | student |
    And the following "groups" exist:
      | course | name          | idnumber       |
      | EDIT   | Review pair   | editor-review  |
    And the following "group members" exist:
      | group         | user    |
      | editor-review | learner |
      | editor-review | peer    |
    And I log in as "coach"
    And I open SmoothLingua review settings for "EDIT"
    And I save SmoothLingua review settings with peer "1" and teacher "1"
    And I open the SmoothLingua "peer" assignments page for "EDIT"
    And I use "Add" for SmoothLingua peer group "Review pair"
    And I log out
    And I log in as "learner"
    And I choose the Moodle answer editor "<editor>"
    And I save SmoothLingua answer navigation as "<navigation>"
    And I am on the "Editor notebook" "smoothlingua activity" page
    And I open SmoothLingua work "editor-owner"
    Then "html[lang='<locale>']" "css_element" should exist
    And "[data-sl-navigation-mode='<navigation>']" "css_element" should exist
    And SmoothLingua node "editor-note" should use "<editor>" with label "<label>"
    And the SmoothLingua answer "editor-note" should show author seed "multiline"
    And the SmoothLingua answer "editor-empty" should show author seed "empty"
    When I enter "cedar" in input "1" of SmoothLingua node "editor-question"
    And I enter "one" in input "1" of SmoothLingua node "editor-inline"
    And I enter "two" in input "2" of SmoothLingua node "editor-inline"
    And I write the "<editor>" SmoothLingua answer in node "editor-note"
    And I submit the SmoothLingua editor work "editor-owner" using "submit"
    Then SmoothLingua node "editor-note" should render the accepted "<editor>" answer
    And the saved SmoothLingua "<editor>" pair for node "editor-note" in "Editor notebook" by "learner" should be "reference"
    When I reload the page
    And I open SmoothLingua work "editor-owner"
    Then SmoothLingua node "editor-note" should render the accepted "<editor>" answer
    When I open the latest SmoothLingua answer history for "editor-owner"
    Then the SmoothLingua history should render the "<editor>" answer
    When I run all adhoc tasks
    And I log out
    And I log in as "peer"
    And I open the SmoothLingua peer queue for "EDIT"
    And I follow "Open review for Journal"
    And I follow "View saved submission for Alex Learner"
    Then the SmoothLingua history should render the "<editor>" answer
    When I open the SmoothLingua peer queue for "EDIT"
    And I follow "Open review for Journal"
    And I press "Confirm review"
    And I log out
    And I log in as "coach"
    And I open the SmoothLingua teacher queue for "EDIT"
    And I follow "Open review for Journal"
    And I follow "View saved submission for Alex Learner"
    Then the SmoothLingua history should render the "<editor>" answer

    Examples:
      | editor          | navigation | locale | label    |
      | TinyMCE         | contents   | en     | Response |
      | TinyMCE         | panel      | ru     | Ответ    |
      | Plain text area | contents   | en     | Response |
      | Plain text area | panel      | ru     | Ответ    |

  @sl_e02
  Scenario Outline: An explicitly empty answer retains its pair across preferences and Redo starts with the seed
    Given I log in as "robin"
    And I choose the Moodle answer editor "<first>"
    And I am on the "Editor notebook" "smoothlingua activity" page
    And I open SmoothLingua work "editor-owner"
    And the SmoothLingua answer "editor-note" should show author seed "multiline"
    And I enter "cedar" in input "1" of SmoothLingua node "editor-question"
    When I clear the SmoothLingua answer in node "editor-note"
    And I submit the SmoothLingua editor work "editor-owner" using "submit"
    Then SmoothLingua node "editor-note" should render the accepted "empty" answer
    And the saved SmoothLingua "<first>" pair for node "editor-note" in "Editor notebook" by "robin" should be "empty"
    When I choose the Moodle answer editor "<second>"
    And I am on the "Editor notebook" "smoothlingua activity" page
    And I open SmoothLingua work "editor-owner"
    Then SmoothLingua node "editor-note" should render the accepted "empty" answer
    And the saved SmoothLingua "<first>" pair for node "editor-note" in "Editor notebook" by "robin" should be "empty"
    When I submit the SmoothLingua editor work "editor-owner" using "redo"
    Then SmoothLingua node "editor-note" should use "<second>" with label "Response"
    And the SmoothLingua answer "editor-note" should show author seed "multiline"
    When I open the latest SmoothLingua answer history for "editor-owner"
    Then the SmoothLingua history should render the "empty" answer
    And the saved SmoothLingua "<first>" pair for node "editor-note" in "Editor notebook" by "robin" should be "empty"
    When the following config values are set as admin:
      | texteditors | <fallback> |
    And I am on the "Editor notebook" "smoothlingua activity" page
    And I open SmoothLingua work "editor-owner"
    Then SmoothLingua node "editor-note" should render the accepted "empty" answer
    When I submit the SmoothLingua editor work "editor-owner" using "redo"
    Then SmoothLingua node "editor-note" should use "<first>" with label "Response"
    And the SmoothLingua answer "editor-note" should show author seed "multiline"

    Examples:
      | first           | second          | fallback |
      | TinyMCE         | Plain text area | tiny     |
      | Plain text area | TinyMCE         | textarea |

  @sl_e03
  Scenario Outline: Branch and step changes keep independent rich or plain drafts
    Given the following "groups" exist:
      | course | name   | idnumber |
      | EDIT   | Pair A | pair-a   |
      | EDIT   | Pair B | pair-b   |
    And the following "group members" exist:
      | group  | user  |
      | pair-a | robin |
      | pair-a | peer  |
      | pair-b | robin |
      | pair-b | peer  |
    And the SmoothLingua lesson "Editor notebook" has group mode "Visible groups"
    And I log in as "coach"
    And I open the SmoothLingua "speech" assignments page for "EDIT"
    And I set the field "Select Managed notebooks" to "1"
    And I preview SmoothLingua "Replace groups" in "Pair" mode for "Pair A,Pair B"
    And I press "Apply changes"
    And I log out
    And I log in as "robin"
    And I choose the Moodle answer editor "<editor>"
    And I am on the "Editor notebook" "smoothlingua activity" page
    And I open SmoothLingua work "editor-owner"
    And I remember the live SmoothLingua answer "editor-note"
    And I replace the SmoothLingua answer in node "editor-note" with:
      """
      Independent answer
      """
    When I press "North trail"
    And I open SmoothLingua work "north-work"
    And I clear the SmoothLingua answer in node "north-note"
    And I press "South trail"
    And I open SmoothLingua work "south-work"
    And I replace the SmoothLingua answer in node "south-note" with:
      """
      South draft
      """
    And I press "North trail"
    And I open SmoothLingua work "north-work"
    Then the SmoothLingua answer draft in "north-note" should be ""
    When I press "South trail"
    And I open SmoothLingua work "south-work"
    Then the SmoothLingua answer draft in "south-note" should be "South draft"
    When I choose the SmoothLingua composition "Pair A"
    And I write "Pair A draft" in the active SmoothLingua composition answer
    And I choose the SmoothLingua composition "Pair B"
    And I write "Pair B draft" in the active SmoothLingua composition answer
    And I choose the SmoothLingua composition "Pair A"
    Then the active SmoothLingua composition answer should retain "Pair A draft"
    When I choose the SmoothLingua composition "Pair B"
    Then the active SmoothLingua composition answer should retain "Pair B draft"
    And the same SmoothLingua answer "editor-note" should still be mounted
    And the SmoothLingua answer draft in "editor-note" should be "Independent answer"
    When I open SmoothLingua work "editor-staged"
    And I press "Ridge route"
    And I replace the SmoothLingua answer in node "ridge-note" with:
      """
      Ridge draft
      """
    And I press "Marsh route"
    Then the SmoothLingua answer "marsh-note" should show author seed "multiline"
    When I clear the SmoothLingua answer in node "marsh-note"
    And I press "Ridge route"
    Then the SmoothLingua answer draft in "ridge-note" should be "Ridge draft"
    When I activate "Done step" in SmoothLingua work "editor-ridge-step"
    And I activate "Next step" in SmoothLingua work "editor-ridge-step"
    Then the SmoothLingua answer draft in "ridge-final-note" should be "Ridge final seed"
    When I press "Marsh route"
    Then the SmoothLingua answer draft in "marsh-note" should be ""
    And the same SmoothLingua answer "editor-note" should still be mounted
    When I open the SmoothLingua settings drawer
    Then the SmoothLingua lesson settings should be "0000" and enabled
    When I toggle the SmoothLingua lesson setting "hidecompleted"
    Then the SmoothLingua lesson settings should be "1000" and enabled
    And the same SmoothLingua answer "editor-note" should still be mounted
    And the SmoothLingua answer draft in "editor-note" should be "Independent answer"
    When I toggle the SmoothLingua lesson setting "hidecompleted"
    Then the SmoothLingua lesson settings should be "0000" and enabled
    And the same SmoothLingua answer "editor-note" should still be mounted
    And the SmoothLingua answer draft in "editor-note" should be "Independent answer"
    When I write the "<editor>" SmoothLingua answer in node "editor-note"
    And I activate "Done" in SmoothLingua work "editor-owner"
    Then SmoothLingua node "editor-note" should render the accepted "<editor>" answer
    When I open "Editor notebook" with the SmoothLingua page query "pageid=notes"
    Then I should see "Follow-up"
    When I open "Editor notebook" with the SmoothLingua page query "pageid=field"
    And I open SmoothLingua work "editor-owner"
    Then SmoothLingua node "editor-note" should render the accepted "<editor>" answer

    Examples:
      | editor          |
      | TinyMCE         |
      | Plain text area |

  @sl_e04
  Scenario: A late real answer Fragment does not initialise the discarded mount
    Given I log in as "robin"
    And I choose the Moodle answer editor "TinyMCE"
    And I am on the "Editor notebook" "smoothlingua activity" page
    And I open SmoothLingua work "editor-staged"
    When I press "Ridge route"
    And I replace the SmoothLingua answer in node "ridge-note" with:
      """
      Ridge draft
      """
    And I activate "Done step" in SmoothLingua work "editor-ridge-step"
    And "Next step" should be available in SmoothLingua work "editor-ridge-step"
    And I observe SmoothLingua submission requests
    And I delay the next real SmoothLingua editor Fragment
    And I activate "Next step" in SmoothLingua work "editor-ridge-step"
    Then the held SmoothLingua editor Fragment should describe the live field "ridge-final-note"
    When I press "Marsh route"
    And I deliver the held SmoothLingua editor Fragment after "marsh-note" mounts
    Then SmoothLingua node "marsh-note" should use "TinyMCE" with label "Response"
    And the focused element is "button[data-sl-tab][aria-selected='true']" "css_element"
    And the browser should have made "1" SmoothLingua submission requests
    When I replace the SmoothLingua answer in node "marsh-note" with:
      """
      Marsh draft
      """
    And I activate "Done step" in SmoothLingua work "editor-marsh-step"
    And "Redo step" should be available in SmoothLingua work "editor-marsh-step"
    And I fail only the next accepted SmoothLingua editor initialisation
    And I activate "Redo step" in SmoothLingua work "editor-marsh-step"
    Then SmoothLingua answer "marsh-note" should retain its multiline author seed after editor initialisation failed
    And the browser should have made "3" SmoothLingua submission requests
    And SmoothLingua has "0" submitted attempts for "robin" in activity "Editor notebook"

  @sl_e05
  Scenario: Written answers accept text only and preserve the separate native inputs
    Given the following "permission overrides" exist:
      | capability                 | permission | role    | contextlevel | reference |
      | tiny/media:use             | Allow      | student | Course       | EDIT      |
      | tiny/recordrtc:use         | Allow      | student | Course       | EDIT      |
      | tiny/recordrtc:recordaudio | Allow      | student | Course       | EDIT      |
    And I log in as "robin"
    And I choose the Moodle answer editor "TinyMCE"
    And I am on the "Editor notebook" "smoothlingua activity" page
    And I open SmoothLingua work "editor-owner"
    Then SmoothLingua answer "editor-note" should offer no attachment tools
    And "[data-sl-node-source='editor-question'] input[type='text'][data-sl-input-index='1']:not([data-sl-text-format])" "css_element" should be visible
    And "[data-sl-node-source='editor-inline'] input[data-sl-input-index='1']:not([data-sl-text-format])" "css_element" should be visible
    And "[data-sl-node-source='editor-inline'] input[data-sl-input-index='2']:not([data-sl-text-format])" "css_element" should be visible
    And "[data-sl-node-source='editor-question'] textarea, [data-sl-node-source='editor-inline'] textarea" "css_element" should not exist
    When I enter "one" in input "1" of SmoothLingua node "editor-inline"
    And I enter "two" in input "2" of SmoothLingua node "editor-inline"
    And I enter "cedar" in input "1" of SmoothLingua node "editor-question"
    And I write a formatted SmoothLingua answer in node "editor-note"
    And I change only the outgoing SmoothLingua answer "attachment" once
    And I activate "Done" in SmoothLingua work "editor-owner"
    Then Moodle should reject the changed SmoothLingua answer without accepting work
    And SmoothLingua has "0" submitted attempts for "robin" in activity "Editor notebook"
    When I change only the outgoing SmoothLingua answer "format" once
    And I activate "Done" in SmoothLingua work "editor-owner"
    Then Moodle should reject the changed SmoothLingua answer without accepting work
    And SmoothLingua has "0" submitted attempts for "robin" in activity "Editor notebook"
    When I activate "Done" in SmoothLingua work "editor-owner"
    Then SmoothLingua work "editor-owner" should show the score "3 of 3 correct (100.00%)"
    And SmoothLingua node "editor-note" should render the accepted "TinyMCE" answer
    When I delay the next real SmoothLingua editor Fragment
    And I activate "Redo" in SmoothLingua work "editor-owner"
    And I remember the real authorised SmoothLingua editor Fragment
    And I log out
    And I am on the "Editor notebook" "smoothlingua activity" page logged in as "outsider"
    Then "[data-sl-answer-editor], [data-sl-editor-registered]" "css_element" should not exist
    And the remembered SmoothLingua editor Fragment should reject this viewer
    And I should not see "Second paragraph"
