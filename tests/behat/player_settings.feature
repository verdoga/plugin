@mod @mod_smoothlingua @javascript
Feature: Save SmoothLingua player settings for the current lesson
  The Moodle drawer controls the current lesson immediately and stores changes for the current user.

  Background:
    Given the following "courses" exist:
      | fullname     | shortname | format |
      | Course Cedar | CEDAR     | topics |
      | Course Hazel | HAZEL     | topics |

  @sl_l01
  Scenario Outline: L01 The Moodle drawer exposes four labelled switches and independent media expansion
    Given the following "users" exist:
      | username | firstname | lastname | lang       |
      | robin    | Robin     | Reed     | <language> |
    And the following "course enrolments" exist:
      | user  | course | role    |
      | robin | CEDAR  | student |
    And the SmoothLingua materials lesson is published as "Material settings" in course "CEDAR"
    And I log in as "robin"
    And I save SmoothLingua profile player flags "0<auto><media>0" and navigation "<navigation>"
    And I open the published SmoothLingua settings lesson "Material settings"
    And I re-open the SmoothLingua drawer using the Moodle controls
    Then the SmoothLingua settings drawer should have the exact "<language>" controls:
      | hidecompleted | <hide-label>  |
      | autoexpand    | <auto-label>  |
      | expandmedia   | <media-label> |
      | subtitles     | <subs-label>  |
    And the SmoothLingua drawer should list "<navigation>" blocks in "<language>"
    And "[data-sl-lesson][data-sl-navigation-mode='<navigation>']" "css_element" should exist
    And the SmoothLingua lesson settings should be "0<auto><media>0" and enabled
    And the stored SmoothLingua flags for "robin" in "Material settings" should be "----"
    And the SmoothLingua authored disclosures should be:
      | listening-practice | <initial-practice> |
      | video              | <initial-media>    |
      | illustration       | <initial-media>    |
    And I observe the SmoothLingua lesson preference requests
    When I set the focus on the "<auto-label>" "checkbox"
    And I press the space key
    Then the focused element is "<auto-label>" "checkbox"
    And the SmoothLingua lesson settings should be "0<newauto><media>0" and enabled
    And the SmoothLingua authored disclosures should be:
      | listening-practice | <changed-practice> |
      | video              | <changed-media>    |
      | illustration       | <changed-media>    |
    When I toggle the SmoothLingua lesson setting "expandmedia"
    Then the SmoothLingua lesson settings should be "0<newauto><newmedia>0" and enabled
    And the SmoothLingua authored disclosures should be:
      | listening-practice | <changed-practice> |
      | video              | <final-media>      |
      | illustration       | <final-media>      |
    And the observed SmoothLingua preference writes should be:
      | autoexpand  | <newauto>  |
      | expandmedia | <newmedia> |
    And the stored SmoothLingua flags for "robin" in "Material settings" should be "-<newauto><newmedia>-"
    When I reload the page
    And I open the SmoothLingua settings drawer
    Then the SmoothLingua lesson settings should be "0<newauto><newmedia>0" and enabled

    Examples:
      | auto | media | newauto | newmedia | language | navigation | initial-practice | initial-media | changed-practice | changed-media | final-media | hide-label                     | auto-label              | media-label           | subs-label                    |
      | 0    | 0     | 1       | 1        | en       | contents   | false            | false         | true             | true          | true        | Hide all completed cards       | Expand all cards        | Expand all media      | Enable subtitles by default    |
      | 0    | 1     | 1       | 0        | ru       | contents   | false            | true          | true             | true          | true        | Скрывать все пройденные карточки | Разворачивать все карточки | Разворачивать все медиа | Включать субтитры по умолчанию |
      | 1    | 0     | 0       | 1        | ru       | panel      | true             | true          | false            | false         | true        | Скрывать все пройденные карточки | Разворачивать все карточки | Разворачивать все медиа | Включать субтитры по умолчанию |
      | 1    | 1     | 0       | 0        | en       | panel      | true             | true          | false            | true          | false       | Hide all completed cards       | Expand all cards        | Expand all media      | Enable subtitles by default    |

  @sl_l02
  Scenario: L02 A local false survives a profile change and is isolated from neighbouring lessons and users
    Given the following "users" exist:
      | username | firstname | lastname |
      | robin    | Robin     | Reed     |
      | wren     | Wren      | Wood     |
    And the following "course enrolments" exist:
      | user  | course | role    |
      | robin | CEDAR  | student |
      | robin | HAZEL  | student |
      | wren  | CEDAR  | student |
    And the SmoothLingua materials lesson is published as "Main settings" in course "CEDAR"
    And the SmoothLingua materials lesson is published as "Same source copy" in course "HAZEL"
    And the following SmoothLingua lesson "Other lesson" is published in "CEDAR":
      | id      | parent | type     | title              | answer | page   |
      | reading |        | text     | Background reading |        | primer |
      | final   |        | task     | Follow-up practice |        | primer |
      | finalq  | final  | question | Follow-up answer   | red    | primer |
    And the following SmoothLingua exercise attempts exist in "Main settings" using "complete-listening"
    And I log in as "robin"
    And I open the published SmoothLingua settings lesson "Main settings"
    And I re-open the SmoothLingua drawer using the Moodle controls
    Then the SmoothLingua lesson settings should be "0000" and enabled
    And the stored SmoothLingua flags for "robin" in "Main settings" should be "----"
    When I save SmoothLingua profile player flags "0100" and navigation "contents"
    And I open the published SmoothLingua settings lesson "Main settings"
    And I open the SmoothLingua settings drawer
    Then the SmoothLingua lesson settings should be "0100" and enabled
    And "Listening practice" "button" should be visible
    When I toggle the SmoothLingua lesson setting "autoexpand"
    And I toggle the SmoothLingua lesson setting "hidecompleted"
    Then the SmoothLingua lesson settings should be "1000" and enabled
    And SmoothLingua node "listening-practice" should be hidden
    And the stored SmoothLingua flags for "robin" in "Main settings" should be "10--"
    When I save SmoothLingua profile player flags "0111" and navigation "contents"
    And I open the published SmoothLingua settings lesson "Other lesson"
    And I open the SmoothLingua settings drawer
    Then the SmoothLingua lesson settings should be "0111" and enabled
    And the stored SmoothLingua flags for "robin" in "Other lesson" should be "----"
    And I should see "Background reading"
    When I toggle the SmoothLingua lesson setting "hidecompleted"
    And I open SmoothLingua work "final"
    And I enter "red" in input "1" of SmoothLingua node "finalq"
    And I activate "Done" in SmoothLingua work "final"
    Then SmoothLingua work "final" should show the score "1 of 1 correct (100.00%)"
    And "[data-sl-node-source=final] [data-sl-work-result]" "css_element" should be visible
    When I reload the page
    Then SmoothLingua node "final" should be hidden
    And SmoothLingua node "reading" should be hidden
    When I open the published SmoothLingua settings lesson "Same source copy"
    And I open the SmoothLingua settings drawer
    Then the SmoothLingua lesson settings should be "0111" and enabled
    And the stored SmoothLingua flags for "robin" in "Same source copy" should be "----"
    When I log out
    And I log in as "wren"
    And I open the published SmoothLingua settings lesson "Main settings"
    And I open the SmoothLingua settings drawer
    Then the SmoothLingua lesson settings should be "0000" and enabled
    And "Listening practice" "button" should be visible
    And the stored SmoothLingua flags for "wren" in "Main settings" should be "----"
    When I log out
    And I log in as "robin"
    And I open the published SmoothLingua settings lesson "Main settings"
    And I open the SmoothLingua settings drawer
    Then the SmoothLingua lesson settings should be "1011" and enabled
    And SmoothLingua node "listening-practice" should be hidden
    And the stored SmoothLingua flags for "robin" in "Main settings" should be "10--"

  @sl_l03
  Scenario Outline: L03 Real AJAX settings updates preserve the current editor and unsent widget values
    Given the following config values are set as admin:
      | texteditors | tiny,textarea |
    And the following "users" exist:
      | username | firstname | lastname | lang       |
      | robin    | Robin     | Reed     | <language> |
      | coach    | Taylor    | Finch    | en         |
      | wren     | Wren      | Wood     | en         |
      | jay      | Jay       | Wells    | en         |
    And the following "course enrolments" exist:
      | user  | course | role    |
      | robin | CEDAR  | student        |
      | wren  | CEDAR  | student        |
      | jay   | CEDAR  | student        |
      | coach | CEDAR  | editingteacher |
    And the following "groups" exist:
      | name   | course | idnumber |
      | Pair A | CEDAR  | cedar-a  |
      | Pair B | CEDAR  | cedar-b  |
    And the following "group members" exist:
      | group   | user  |
      | cedar-a | robin |
      | cedar-a | wren  |
      | cedar-b | robin |
      | cedar-b | jay   |
    And the SmoothLingua submission fixture "score-coverage" is published as "Score settings" in course "CEDAR"
    And the SmoothLingua submission fixture "work-variant" is published as "Variant settings" in course "CEDAR"
    And the following SmoothLingua lesson "Managed settings" is published in "CEDAR":
      | id      | parent | type     | title                 | answer | page  |
      | routes  |        | variants | Cedar settings routes |        | field |
      | common  | routes | task     | Common activity       |        | field |
      | commonq | common | question | Common observation    | red    | field |
      | north   | routes | variant  | North                 |        | field |
      | northq  | north  | question | Northern observation  | red    | field |
      | south   | routes | variant  | South                 |        | field |
      | southq  | south  | question | Southern observation  | red    | field |
    And the SmoothLingua lesson "Managed settings" has group mode "Visible groups"
    And I log in as "coach"
    And I open the SmoothLingua "speech" assignments page for "CEDAR"
    And I set the field "Select Cedar settings routes" to "1"
    And I preview SmoothLingua "Replace groups" in "Pair" mode for "Pair A,Pair B"
    And I press "Apply changes"
    And I log out
    And I log in as "robin"
    And I save SmoothLingua profile player flags "0000" and navigation "<navigation>"
    And I open the published SmoothLingua settings lesson "Score settings"
    And I open SmoothLingua work "free-controls-owner"
    And I enter "The unsent draft" in input "1" of SmoothLingua node "free-question"
    And I choose option "2" for input "1" of SmoothLingua node "free-single"
    And I place original SmoothLingua items "1:3" in "free-numbered"
    And I type "A separate editor draft" into the mounted SmoothLingua TinyMCE answer in "standalone-textarea"
    And I open the SmoothLingua settings drawer
    And I record the SmoothLingua learning state in "Score settings"
    And I set the focus on the "[data-sl-settings] input[type=checkbox][data-sl-preference=autoexpand]" "css_element"
    And I remember the open SmoothLingua settings exercise draft:
      | text     | free-question       | The unsent draft        |
      | radio    | free-single         | 2                       |
      | ordering | free-numbered       | 1:3                     |
      | TinyMCE  | standalone-textarea | A separate editor draft |
    And I observe the SmoothLingua lesson preference requests
    When I toggle the SmoothLingua lesson setting "autoexpand"
    And I toggle the SmoothLingua lesson setting "expandmedia"
    And I toggle the SmoothLingua lesson setting "subtitles"
    And I toggle the SmoothLingua lesson setting "hidecompleted"
    Then the SmoothLingua lesson settings should be "1111" and enabled
    And the observed SmoothLingua preference writes should be:
      | autoexpand    | 1 |
      | expandmedia   | 1 |
      | subtitles     | 1 |
      | hidecompleted | 1 |
    And the remembered SmoothLingua settings exercise draft should still be mounted and unchanged
    And the SmoothLingua learning state in "Score settings" should match the recorded state
    And the stored SmoothLingua flags for "robin" in "Score settings" should be "1111"
    When I click on "<done>" "button" in the "[data-sl-node-source=standalone-textarea]" "css_element"
    Then SmoothLingua work "standalone-textarea" should be completed
    And the SmoothLingua lesson settings should be "1111" and enabled
    When I click on "<redo>" "button" in the "[data-sl-node-source=standalone-textarea]" "css_element"
    Then "<done>" "button" in the "[data-sl-node-source=standalone-textarea]" "css_element" should be visible
    And the SmoothLingua lesson settings should be "1111" and enabled
    And SmoothLingua input "1" of "free-question" should be editable with value "The unsent draft"
    When I reload the page
    And I open the SmoothLingua settings drawer
    Then the SmoothLingua lesson settings should be "1111" and enabled

    When I save SmoothLingua profile player flags "1110" and navigation "<navigation>"
    And I open the published SmoothLingua settings lesson "Variant settings"
    And I open the SmoothLingua settings drawer
    And I toggle the SmoothLingua lesson setting "subtitles"
    And I open SmoothLingua work "neighbour-owner"
    And I enter "Another live draft" in input "1" of SmoothLingua node "neighbour-input"
    And I open SmoothLingua work "route-owner"
    And I press "Ridge route"
    And I enter "A ridge draft" in input "1" of SmoothLingua node "ridge-input"
    And I accept an earlier work fragment after editing settings in two browser tabs for "Variant settings"
    Then SmoothLingua input "1" of "marsh-input" should be editable with value ""
    And the SmoothLingua lesson settings should be "0110" and enabled
    And SmoothLingua input "1" of "neighbour-input" should be editable with value "Another live draft"
    When I press "Ridge route"
    Then SmoothLingua input "1" of "ridge-input" should be editable with value "A ridge draft"
    And the stored SmoothLingua flags for "robin" in "Variant settings" should be "0--0"
    When I open the published SmoothLingua settings lesson "Managed settings"
    And I open the SmoothLingua settings drawer
    And I toggle the SmoothLingua lesson setting "subtitles"
    And I choose the SmoothLingua composition "Pair A"
    And I open SmoothLingua work "common"
    And I enter "Composition draft" in input "1" of SmoothLingua node "commonq"
    And I choose the SmoothLingua composition "Pair B"
    Then the SmoothLingua lesson settings should be "1111" and enabled
    And SmoothLingua input "1" of "commonq" should be editable with value "Composition draft"
    And the stored SmoothLingua flags for "robin" in "Managed settings" should be "---1"

    Examples:
      | language | navigation | done   | redo            |
      | en       | contents   | Done   | Redo            |
      | ru       | panel      | Готово | Выполнить заново |

  @sl_l04
  Scenario Outline: L04 The latest intent is durable after response delay or a rejected write and retry
    Given the following "users" exist:
      | username | firstname | lastname |
      | robin    | Robin     | Reed     |
    And the following "course enrolments" exist:
      | user  | course | role    |
      | robin | CEDAR  | student |
    And the SmoothLingua materials lesson is published as "Material race" in course "CEDAR"
    And the SmoothLingua navigation lesson with title "Next lesson" is published as "Next lesson" in course "CEDAR"
    And I log in as "robin"
    And I open the published SmoothLingua settings lesson "Material race"
    And I open SmoothLingua work "listening-practice"
    And I enter "Unsent draft in the race" in input "1" of SmoothLingua node "listen-observation"
    And the SmoothLingua authored disclosures should be:
      | video | false |
    When I open the SmoothLingua material for node "video"
    And I play, pause and close the stock SmoothLingua video "video"
    Then the SmoothLingua authored disclosures should be:
      | video | false |
    And I open the SmoothLingua settings drawer
    And I remember the open SmoothLingua settings exercise draft:
      | text | listen-observation | Unsent draft in the race |
    And I observe the SmoothLingua lesson preference requests
    And the SmoothLingua lesson settings should be "0000" and enabled
    When I exercise the real SmoothLingua settings race "<condition>" in "Material race" towards "Next lesson"
    Then the stored SmoothLingua flags for "robin" in "Material race" should be "--<saved>-"
    When I save SmoothLingua profile player flags "0010" and navigation "contents"
    And I open the published SmoothLingua settings lesson "Material race"
    And I open the SmoothLingua settings drawer
    Then the SmoothLingua lesson settings should be "00<saved>0" and enabled

    Examples:
      | condition        | saved |
      | delayed response | 0     |
      | lesson lock      | 1     |

  @sl_l05
  Scenario: L05 Recording a preference requires a valid Moodle session and access to its target lesson
    Given the following config values are set as admin:
      | guestloginbutton | 1 |
    And the following "users" exist:
      | username | firstname | lastname |
      | robin    | Robin     | Reed     |
      | wren     | Wren      | Wood     |
    And the following "course enrolments" exist:
      | user  | course | role    |
      | robin | CEDAR  | student |
      | wren  | CEDAR  | student |
    And I set the following system permissions of "Student" role:
      | capability              | permission |
      | mod/smoothlingua:submit | Prohibit   |
    And I set the following system permissions of "Guest" role:
      | capability           | permission |
      | mod/smoothlingua:view | Allow      |
    And the SmoothLingua materials lesson is published as "View-only settings" in course "CEDAR"
    And the SmoothLingua materials lesson is published as "Closed settings" in course "HAZEL"
    And I am on the "Course Cedar" "enrolment methods" page logged in as "admin"
    And I click on "Edit" "link" in the "Guest access" "table_row"
    And I set the field "Allow guest access" to "Yes"
    And I press "Save changes"
    And I log out
    And I log in as "robin"
    And I open the published SmoothLingua settings lesson "View-only settings"
    And I open the SmoothLingua settings drawer
    Then the SmoothLingua lesson settings should be "0000" and enabled
    And Moodle should allow "robin" to view "View-only settings" without submitting work
    And "[data-sl-lesson] [data-sl-work-action]" "css_element" should not exist
    When I observe the SmoothLingua lesson preference requests
    And I toggle the SmoothLingua lesson setting "autoexpand"
    Then the observed SmoothLingua preference writes should be:
      | autoexpand | 1 |
    And "[data-sl-lesson] [data-sl-work-action]" "css_element" should not exist
    And the stored SmoothLingua flags for "robin" in "View-only settings" should be "-1--"
    And the real Moodle preference transport for "View-only settings" rejects:
      | GET               |
      | missing sesskey   |
      | bad sesskey       |
      | unknown flag      |
      | noncanonical cmid |
      | numeric value     |
      | boolean value     |
      | array value       |
      | object value      |
      | no cookie         |
      | null value        |
      | missing value     |
      | foreign user      |
      | foreign lesson    |
      | unknown value     |
    And the real Moodle preference transport for "Closed settings" rejects:
      | inaccessible course |
    And the stored SmoothLingua flags for "robin" in "Closed settings" should be "----"
    When I log out
    And I log in as "wren"
    And I open the published SmoothLingua settings lesson "View-only settings"
    And I open the SmoothLingua settings drawer
    Then the SmoothLingua lesson settings should be "0000" and enabled
    And the real Moodle preference transport for "Closed settings" rejects:
      | inaccessible course |
    And the stored SmoothLingua flags for "wren" in "View-only settings" should be "----"
    When I log out
    And I visit "/login/index.php"
    And I press "Log in as guest"
    And I open the published SmoothLingua settings lesson "View-only settings"
    And I open the SmoothLingua settings drawer
    Then the SmoothLingua lesson settings should be "0000" and disabled
    And "[data-sl-statistics] time, [data-sl-statistics] dd:nth-of-type(2)" "css_element" should not exist
    And the real Moodle preference transport for "View-only settings" rejects:
      | guest |
    And the stored SmoothLingua flags for "robin" in "View-only settings" should be "-1--"
    And the stored SmoothLingua flags for "guest" in "View-only settings" should be "----"
