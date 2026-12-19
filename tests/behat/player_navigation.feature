@mod @mod_smoothlingua
Feature: Read and navigate a published SmoothLingua lesson
  As an enrolled learner
  I want to find a page, explore its materials and choose which cards to display
  So that I can resume reading with my own preferences and recorded progress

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

  @javascript @sl_n01
  Scenario Outline: Boost exposes one literal lesson title from the course and a direct GET
    Given the following "courses" exist:
      | fullname  | shortname | format   | activitytype |
      | <course>  | BRANCH    | <format> | smoothlingua |
    And the following "course enrolments" exist:
      | user | course | role    |
      | robin | BRANCH | student |
    And the test user "robin" has Moodle profile language "<lang>"
    And the SmoothLingua navigation lesson with title "<title>" is published as "<activity>" in course "BRANCH"
    When I am on the "BRANCH" "course" page logged in as "robin"
    And I enter the SmoothLingua lesson "<activity>" from course format "<format>"
    Then the SmoothLingua document language should be "<lang>"
    And the SmoothLingua primary heading should be "<title>"
    And "[data-sl-protected] > h2" "css_element" should exist
    And I should see "Under the canopy" in the "[data-sl-protected] > h2" "css_element"
    And the SmoothLingua page heading should be "Page Birch"
    When I open "<activity>" with the SmoothLingua page query "pageid=zero"
    Then the SmoothLingua primary heading should be "<title>"
    And the SmoothLingua page heading should be "0"

    Examples:
      | format         | course       | activity       | title                                                      | lang |
      | topics         | Course Maple | Activity Maple | Activity Maple                                             | en   |
      | topics         | Course Maple | Activity Maple | Unit &#65; & <b>H</b> with a long author heading for Moodle | ru   |
      | singleactivity | Lesson Pine  | Activity Maple | Lesson Pine                                                | ru   |
      | singleactivity | Course Hazel | Activity Maple | 0                                                          | en   |

  @javascript
  Scenario: A historical publication without a name uses the activity title
    Given the SmoothLingua navigation lesson with title "" is published as "Activity Maple" in course "CEDAR"
    When I am on the "maple" "activity" page logged in as "robin"
    Then the SmoothLingua primary heading should be "Activity Maple"
    And the SmoothLingua page heading should be "Page Birch"

  @javascript
  Scenario Outline: A direct page ID and a page locator open the same native player
    Given the SmoothLingua navigation lesson with title "Lesson Pine" is published as "Activity Maple" in course "CEDAR"
    And I log in as "robin"
    When I open "Activity Maple" with the SmoothLingua page query "<query>"
    Then "//h3[normalize-space(.)='Page 2']" "xpath_element" should be visible
    And "Exercise Elm" "button" should be visible
    And "[role='main'] .nav-pills" "css_element" should not exist
    And "[role='main'] pre" "css_element" should not exist
    And I select SmoothLingua page "Quiet page" in the "contents" navigation
    And "//h3[normalize-space(.)='Quiet page']" "xpath_element" should be visible
    And I should see "This page has no content."
    And I should not see "The current filter hides all materials on this page."

    Examples:
      | query                                                                 |
      | pageid=Birch%20%2B%2F%252B                                            |
      | page=b496b00c86dd77e7b77bf8751d706f30109b2e6b927fd0d23151df72e9729ff7 |

  @javascript @accessibility @sl_n02
  Scenario Outline: Skip to the page and operate disclosures using the keyboard
    Given the SmoothLingua navigation lesson with title "Lesson Pine" is published as "Activity Maple" in course "CEDAR"
    And the test user "robin" has Moodle profile language "<lang>"
    And I am on the "maple" "activity" page logged in as "robin"
    And the SmoothLingua document language should be "<lang>"
    And I set the focus on the "<skip>" "link"
    When I press the enter key
    Then the focused element is "//h3[@tabindex='-1' and normalize-space(.)='Page Birch']" "xpath_element"
    And the browser accessibility tree should expose the heading "<note>" at level "5"
    And I should see "A note before practice."
    And "//h5//button[@aria-expanded='true' and normalize-space(.)='<note>']" "xpath_element" should be visible
    And I set the focus on the "<note>" "button"
    And I press the space key
    And "//*[@hidden and @id=//h5//button[normalize-space(.)='<note>']/@aria-controls]" "xpath_element" should exist
    And I should not see "A note before practice."
    And the focused element is "<note>" "button"
    And I press the enter key
    And I should see "A note before practice."
    And the browser accessibility tree should expose the heading "<exercise-heading>" at level "4"
    And "//h4//button[@data-sl-disclosure][.//*[@data-sl-card-title-text][normalize-space(.)='Exercise Oak']]" "xpath_element" should be visible
    And the browser accessibility tree should omit the heading "<step-heading>"
    And I set the focus on the "//h4//button[@data-sl-disclosure][.//*[@data-sl-card-title-text][normalize-space(.)='Exercise Oak']]" "xpath_element"
    And I press the enter key
    And the browser accessibility tree should expose the heading "<step-heading>" at level "5"
    And "//h5//button[@data-sl-disclosure][.//*[@data-sl-card-title-text][normalize-space(.)='Step one']]" "xpath_element" should be visible
    And the browser accessibility tree should expose the heading "<positions>" at level "6"
    And I should not see "Look for a second leaf."
    And I should not see "Look at the leaf margins."
    And I click on "<hint>" "button"
    And I should see "Look at the leaf margins."
    And I set the focus on the "<hint>" "button"
    And I click on "//h4//button[@data-sl-disclosure][.//*[@data-sl-card-title-text][normalize-space(.)='Exercise Oak']]" "xpath_element"
    And the focused element is "//h4//button[@data-sl-disclosure][.//*[@data-sl-card-title-text][normalize-space(.)='Exercise Oak']]" "xpath_element"
    And the browser accessibility tree should omit the heading "<positions>"
    And the browser accessibility tree should omit the heading "<hint>"
    And I should see "<closed>" in the "[data-sl-status][role='status'][aria-live='polite'][aria-atomic='true']" "css_element"
    And I press the enter key
    And I should see "Look at the leaf margins."

    Examples:
      | lang | skip                       | note       | positions | hint      | closed                 | exercise-heading       | step-heading  |
      | en   | Skip to lesson content     | Note       | Positions | Hint      | Exercise Oak closed.   | Exercise Exercise Oak  | Step Step one |
      | ru   | Перейти к содержимому урока | Примечание | Позиции   | Подсказка | Закрыто: Exercise Oak. | Упражнение Exercise Oak | Шаг Step one  |

  @javascript
  Scenario: Filter completed practice independently of manual review progress
    Given the SmoothLingua navigation lesson with title "Lesson Pine" is published as "Activity Maple" in course "CEDAR"
    And the following "users" exist:
      | username | firstname | lastname |
      | teacher  | Terry     | Teacher  |
    And the following "course enrolments" exist:
      | user    | course | role    |
      | teacher | CEDAR  | teacher |
    And the following "groups" exist:
      | course | name | idnumber |
      | CEDAR  | Pair | pair     |
    And the following "group members" exist:
      | group | user  |
      | pair  | robin |
      | pair  | wren  |
    And I log in as "admin"
    And I open the SmoothLingua "peer" assignments page for "CEDAR"
    And I use "Add" for SmoothLingua peer group "Pair"
    And I log out
    And I am on the "maple" "activity" page logged in as "robin"
    And I open SmoothLingua work "oak"
    And I place original SmoothLingua items "1:1,2:2" in "positions"
    And I activate "Done step" in SmoothLingua work "step-one"
    And I activate "Done step" in SmoothLingua work "step-two"
    And I activate "Done exercise" in SmoothLingua work "oak"
    And SmoothLingua work "oak" should be completed
    And I select SmoothLingua page "Page 2" in the "contents" navigation
    And I open SmoothLingua work "elm"
    And I enter "Elm" in input "1" of SmoothLingua node "elm-question"
    And I activate "Done" in SmoothLingua work "elm"
    And SmoothLingua work "elm" should be completed
    And I run all adhoc tasks
    And I log out
    And I log in as "wren"
    And I open the SmoothLingua peer queue for "CEDAR"
    And I follow "Open review for Exercise Elm"
    And I press "Confirm review"
    And I should see "Review confirmed."
    And I log out
    And I record the SmoothLingua learning state in "Activity Maple"
    And I am on the "maple" "activity" page logged in as "robin"
    Then I open the SmoothLingua settings drawer
    And I should see "1 of 2" in the "[data-sl-statistics]" "css_element"
    And I should see "Peer review pending" in the "//*[@data-sl-entry='exercise'][.//button[contains(normalize-space(.),'Exercise Oak')]]" "xpath_element"
    And I open SmoothLingua work "oak"
    And I open SmoothLingua information for "oak"
    And SmoothLingua review stage "Teacher review" shows "Waiting"
    And I should not see "Peer review" in the "//*[@data-sl-entry='exercise'][.//button[contains(normalize-space(.),'Exercise Ash')]]" "xpath_element"
    And I should not see "Teacher review" in the "//*[@data-sl-entry='exercise'][.//button[contains(normalize-space(.),'Exercise Ash')]]" "xpath_element"
    When I set the field "Hide all completed cards" to "1"
    Then "Exercise Oak" "button" should not be visible
    And the browser accessibility tree should omit the heading "Note"
    And I should not see "A note before practice."
    And I should see "Between the exercises."
    And "Exercise Ash" "button" should be visible
    And I should not see "After both exercises."
    And the focused element is "Hide all completed cards" "checkbox"
    And I select SmoothLingua page "Page 2" in the "contents" navigation
    And I open the SmoothLingua settings drawer
    And the field "Hide all completed cards" matches value "1"
    And I should see "The current filter hides all materials on this page."
    And "Exercise Elm" "button" should not be visible
    And I set the field "Hide all completed cards" to "0"
    And I should see "Peer review completed"
    And I should see "Teacher review pending"
    And I log out
    And I am on the "maple" "activity" page logged in as "wren"
    And I open the SmoothLingua settings drawer
    And I should see "0 of 2" in the "[data-sl-statistics]" "css_element"
    And I should not see "Peer review pending"
    And I should not see "Teacher review pending"
    And the SmoothLingua learning state in "Activity Maple" should match the recorded state

  @javascript
  Scenario: Display preferences survive a course return and a new login and belong to one learner
    Given the SmoothLingua navigation lesson with title "Lesson Pine" is published as "Activity Maple" in course "CEDAR"
    And I am on the "maple" "activity" page logged in as "robin"
    And I open the SmoothLingua settings drawer
    And the field "Hide all completed cards" matches value "0"
    And the field "Expand all cards" matches value "0"
    When I set the field "Expand all cards" to "1"
    And I set the field "Hide all completed cards" to "1"
    And I select SmoothLingua page "0" in the "contents" navigation
    Then I should see "Only theory on this page."
    And I follow the "CEDAR" course breadcrumb
    And I log out
    And I am on the "maple" "activity" page logged in as "robin"
    And I open the SmoothLingua settings drawer
    And the field "Hide all completed cards" matches value "1"
    And the field "Expand all cards" matches value "1"
    And the browser accessibility tree should expose the heading "Step Step one" at level "5"
    And "//h5//button[@data-sl-disclosure][.//*[@data-sl-card-title-text][normalize-space(.)='Step one']]" "xpath_element" should be visible
    And I should see "Look at the leaf margins."
    And the browser accessibility tree should omit the heading "Step Step two"
    And I should not see "Look for a second leaf."
    And I should not see "After both exercises."
    And I log out
    And I am on the "maple" "activity" page logged in as "wren"
    And I open the SmoothLingua settings drawer
    And the field "Hide all completed cards" matches value "0"
    And the field "Expand all cards" matches value "0"
    And the browser accessibility tree should omit the heading "Step Step one"
    And I should see "After both exercises."

  @javascript @accessibility
  Scenario: A narrow viewport keeps the page switcher usable and supports keyboard navigation between free variants
    Given the SmoothLingua navigation lesson with title "Lesson Pine" is published as "Activity Maple" in course "CEDAR"
    And I change viewport size to "320x800" without runtime scaling
    And I am on the "maple" "activity" page logged in as "robin"
    And I save my SmoothLingua profile navigation as "panel" through Moodle preferences
    And I open "Activity Maple" with the SmoothLingua page query "pageid=birch"
    And I close block drawer if open
    When I select SmoothLingua page "Routes" in the "panel" navigation
    Then "//h3[normalize-space(.)='Routes']" "xpath_element" should be visible
    And I should not see "Walk east."
    And I should not see "Walk west."
    And I set the focus on the "//*[@role='tab'][.//*[@data-sl-card-title-text][normalize-space(.)='East']]" "xpath_element"
    And I press the right key
    And the focused element is "//*[@role='tab' and @aria-selected='true'][.//*[@data-sl-card-title-text][normalize-space(.)='West']]" "xpath_element"
    And I should see "Walk west."
    And I should not see "Walk east."
    And I press the end key
    And the focused element is "//*[@role='tab' and @aria-selected='true'][.//*[@data-sl-card-title-text][normalize-space(.)='North']]" "xpath_element"
    And I should see "Walk north."
    And I press the right key
    And the focused element is "//*[@role='tab' and @aria-selected='true'][.//*[@data-sl-card-title-text][normalize-space(.)='East']]" "xpath_element"
    And I should see "Walk east."
    And I press the tab key
    And the focused element is "//*[@role='tabpanel' and not(@hidden) and contains(.,'Walk east.')]" "xpath_element"
    And I follow the "CEDAR" course breadcrumb
    And the url should match "/course/view\.php\?id=[0-9]+"

  @javascript
  Scenario: A completed later exercise hides only its preceding theory and the page tail
    Given the SmoothLingua navigation lesson with title "Lesson Pine" is published as "Activity Maple" in course "CEDAR"
    And the following SmoothLingua exercise attempts exist in "Activity Maple" using "complete-later-exercise"
    And I am on the "maple" "activity" page logged in as "robin"
    And I open the SmoothLingua settings drawer
    And SmoothLingua work "oak" should be not completed
    And SmoothLingua work "ash" should be completed
    When I set the field "Hide all completed cards" to "1"
    Then I should see "A note before practice."
    And "Exercise Oak" "button" should be visible
    And I should not see "Between the exercises."
    And "Exercise Ash" "button" should not be visible
    And I should not see "After both exercises."
    And I set the field "Hide all completed cards" to "0"
    And I should see "Between the exercises."
    And "Exercise Ash" "button" should be visible
    And I should see "After both exercises."

  @javascript @sl_n03
  Scenario Outline: One author navigation and separate settings and statistics use the Moodle block drawer
    Given the test user "robin" has Moodle profile language "<lang>"
    And the SmoothLingua navigation lesson with title "Lesson Pine" is published as "Activity Maple" in course "CEDAR"
    And the following "blocks" exist:
      | blockname    | contextlevel | reference | pagetypepattern | showinsubcontexts | defaultregion |
      | online_users | Course       | CEDAR     | mod-smoothlingua-* | 1             | side-pre      |
    And I log in as "robin"
    And I save my SmoothLingua profile navigation as "<mode>" through Moodle preferences
    When I open "Activity Maple" with the SmoothLingua page query "pageid=birch"
    And I re-open the SmoothLingua drawer using the Moodle controls
    Then the SmoothLingua drawer should list "<mode>" blocks in "<lang>"
    And "[data-block='online_users']" "css_element" should be visible
    And "[data-sl-settings] input[type='checkbox']" "css_element" should exist
    And "[data-sl-lesson] a[href*='/course/view.php']" "css_element" should not exist
    When I select SmoothLingua page "<second>" in the "<mode>" navigation
    Then the SmoothLingua page heading should be "<second>"
    And the url should match "/mod/smoothlingua/view\.php\?.*page=b496b00c86dd77e7b77bf8751d706f30109b2e6b927fd0d23151df72e9729ff7"
    And the SmoothLingua "<mode>" navigation should show only "<second>" as the current page

    Examples:
      | mode     | lang | second     |
      | contents | en   | Page 2     |
      | contents | ru   | Страница 2 |
      | panel    | en   | Page 2     |
      | panel    | ru   | Страница 2 |

  @javascript @sl_n04
  Scenario Outline: Footer traversal crosses pages and correctly enters an adjacent lesson in each direction
    Given the test user "robin" has Moodle profile language "<lang>"
    And the following SmoothLingua lesson "Main Trail" is published in "CEDAR":
      | id    | parent | type | title           | answer | page  |
      | first |        | text | First material  |        | Alpha |
      | mid   |        | text | Middle material |        | Beta  |
      | last  |        | text | Last material   |        | Gamma |
    And the SmoothLingua lesson "Last clearing" with one page is published in "CEDAR"
    And Moodle places SmoothLingua lesson "Last clearing" inside subsection "Nested path" after lesson "Main Trail"
    And I log in as "robin"
    And I save my SmoothLingua profile navigation as "<mode>" through Moodle preferences
    When I open "Main Trail" with the SmoothLingua page query "pageid=Alpha"
    Then the SmoothLingua navigation mode should be "<mode>"
    And the SmoothLingua document language should be "<lang>"
    And the SmoothLingua footer should list these targets:
      | rel  | label                     | activity   | page |
      | next | <nextpage> — Beta         | Main Trail | Beta |
    When I follow the SmoothLingua footer "next"
    Then the SmoothLingua page heading should be "Beta"
    And the SmoothLingua footer should list these targets:
      | rel  | label                      | activity   | page  |
      | prev | <previouspage> — Alpha     | Main Trail | Alpha |
      | next | <nextpage> — Gamma         | Main Trail | Gamma |
    When I follow the SmoothLingua footer "next"
    Then the SmoothLingua page heading should be "Gamma"
    And the SmoothLingua footer should list these targets:
      | rel  | label                          | activity      | page          |
      | prev | <previouspage> — Beta          | Main Trail    | Beta          |
      | next | <nextlesson> — Last clearing   | Last clearing | last-clearing |
    When I follow the SmoothLingua footer "next"
    Then the SmoothLingua primary heading should be "Last clearing"
    And the SmoothLingua footer should list these targets:
      | rel  | label                         | activity   | page  |
      | prev | <previouslesson> — Main Trail | Main Trail | Gamma |
    When I follow the SmoothLingua footer "previous"
    Then the SmoothLingua page heading should be "Gamma"
    When I follow the SmoothLingua footer "previous"
    And I follow the SmoothLingua footer "previous"
    Then the SmoothLingua page heading should be "Alpha"

    Examples:
      | mode     | lang | nextpage          | previouspage         | nextlesson     | previouslesson |
      | contents | en   | Next page         | Previous page         | Next lesson    | Previous lesson |
      | contents | ru   | Следующая страница | Предыдущая страница   | Следующий урок | Предыдущий урок |
      | panel    | en   | Next page         | Previous page         | Next lesson    | Previous lesson |
      | panel    | ru   | Следующая страница | Предыдущая страница   | Следующий урок | Предыдущий урок |

  @javascript @sl_n05
  Scenario Outline: A hidden neighbour is skipped for the learner and remains available to the teacher
    Given the test user "robin" has Moodle profile language "<lang>"
    And the following "users" exist:
      | username | firstname | lastname |
      | coach   | Taylor    | Finch    |
    And the following "course enrolments" exist:
      | user  | course | role           |
      | coach | CEDAR  | editingteacher |
    And the SmoothLingua lesson "First checkpoint" with one page is published in "CEDAR"
    And the SmoothLingua lesson "Hidden checkpoint" with one page is published in "CEDAR"
    And the SmoothLingua lesson "Final checkpoint" with one page is published in "CEDAR"
    And the SmoothLingua lesson "Hidden checkpoint" is hidden in Moodle
    And I log in as "robin"
    And I save my SmoothLingua profile navigation as "<mode>" through Moodle preferences
    And I change viewport size to "320x800" without runtime scaling
    When I open "First checkpoint" with the SmoothLingua page query "pageid=first-checkpoint"
    Then the SmoothLingua document language should be "<lang>"
    And the SmoothLingua footer should list these targets:
      | rel  | label                         | activity         | page             |
      | next | <nextlesson> — Final checkpoint | Final checkpoint | final-checkpoint |
    And the authenticated SmoothLingua document and player data should omit:
      | Hidden checkpoint |
    When I follow the SmoothLingua footer "next"
    Then the SmoothLingua primary heading should be "Final checkpoint"
    When I open "Hidden checkpoint" with the SmoothLingua page query "pageid=hidden-checkpoint"
    Then "[data-sl-lesson]" "css_element" should not exist
    When I log out
    And I log in as "coach"
    And I open "First checkpoint" with the SmoothLingua page query "pageid=first-checkpoint"
    Then the SmoothLingua footer should list these targets:
      | rel  | label                           | activity          | page              |
      | next | Next lesson — Hidden checkpoint | Hidden checkpoint | hidden-checkpoint |

    Examples:
      | mode     | lang | nextlesson     |
      | contents | en   | Next lesson    |
      | panel    | ru   | Следующий урок |

  @javascript @sl_n06
  Scenario Outline: The language lesson uses its own footer while a neighbouring activity keeps Moodle navigation
    Given the following config values are set as admin:
      | enablelinearnav | 1 | format_<format> |
    And the following "activities" exist:
      | activity | name      | course |
      | page     | Core page | CEDAR  |
    And the SmoothLingua lesson "Single trail" with one page is published in "CEDAR"
    And the SmoothLingua lesson "Single trail" uses the Moodle course format "<format>"
    When I am on the "Core page" "page activity" page logged in as "robin"
    Then "<corenav>" "css_element" should exist
    When I open "Single trail" with the SmoothLingua page query "pageid=single-trail"
    Then the SmoothLingua primary heading should be "Single trail"
    And "[data-sl-footer-navigation] nav" "css_element" should not exist
    And ".course-linear-navigation-link, #prev-activity-link, #next-activity-link, #jump-to-activity" "css_element" should not exist
    And "[data-sl-statistics]" "css_element" should exist

    Examples:
      | format | corenav                        |
      | topics | .course-linear-navigation-link |
      | social | #next-activity-link            |

  @sl_n07
  Scenario Outline: Server-rendered navigation and the Moodle form support reading without JavaScript
    Given the test user "robin" has Moodle profile language "<lang>"
    And the SmoothLingua navigation lesson with title "Lesson Pine" is published as "Activity Maple" in course "CEDAR"
    And the SmoothLingua lesson "Final trail" with one page is published in "CEDAR"
    And I log in as "robin"
    And I save my SmoothLingua profile navigation as "<mode>" through Moodle preferences
    When I open "Activity Maple" with the SmoothLingua page query "pageid=birch"
    Then the SmoothLingua document language should be "<lang>"
    And the SmoothLingua primary heading should be "Lesson Pine"
    And the SmoothLingua navigation mode should be "<mode>"
    And the SmoothLingua page heading should be "Page Birch"
    When I select SmoothLingua page "Routes" in the "<mode>" navigation
    Then the SmoothLingua page heading should be "Routes"
    When I follow the SmoothLingua footer "next"
    Then the SmoothLingua primary heading should be "Final trail"
    When I follow the SmoothLingua footer "previous"
    Then the SmoothLingua primary heading should be "Lesson Pine"
    And the SmoothLingua page heading should be "Routes"
    When I follow the SmoothLingua footer "previous"
    Then the SmoothLingua page heading should be "Quiet page"

    Examples:
      | mode     | lang |
      | contents | en   |
      | panel    | ru   |

  @javascript @sl_audit_disclosures
  Scenario: The lesson setting opens every admitted card after a submission and a work variant change
    Given the SmoothLingua submission fixture "disclosure-policy" is published as "Disclosure policies" in course "CEDAR"
    And I log in as "robin"
    And I save SmoothLingua profile player flags "0000" and navigation "contents"
    And I open "Disclosure policies" with the SmoothLingua page query "pageid=main"
    And I open the SmoothLingua settings drawer
    Then the SmoothLingua lesson settings should be "0000" and enabled
    And the SmoothLingua authored disclosures should be:
      | policy-note   | true  |
      | policy-script | false |
      | policy-media  | false |
    And "[data-sl-node-source='policy-key']" "css_element" should not exist
    And the authenticated SmoothLingua document and player data should omit:
      | Field marker solution revealed after the accepted submission. |
    When I click on "//button[@data-sl-disclosure][.//*[@data-sl-card-title-text and normalize-space(.)='Field note']]" "xpath_element"
    Then the SmoothLingua authored disclosures should be:
      | policy-note | false |
    When I observe the SmoothLingua lesson preference requests
    And I toggle the SmoothLingua lesson setting "autoexpand"
    Then the SmoothLingua lesson settings should be "0100" and enabled
    And the SmoothLingua authored disclosures should be:
      | policy-note   | true |
      | policy-script | true |
      | policy-media  | true |
    And SmoothLingua node "policy-media" should be paused at zero
    And the observed SmoothLingua preference writes should be:
      | autoexpand | 1 |
    And "[data-sl-node-source='policy-key']" "css_element" should not exist
    And the authenticated SmoothLingua document and player data should omit:
      | Field marker solution revealed after the accepted submission. |
    When I enter "cedar" in input "1" of SmoothLingua node "policy-question"
    And I activate "Done" in SmoothLingua work "policy-owner"
    Then SmoothLingua work "policy-owner" should be completed
    And SmoothLingua has "1" submitted attempts for "robin" in activity "SLDP1"
    And the SmoothLingua authored disclosures should be:
      | policy-key | true |
    And I should see "Field marker solution revealed after the accepted submission."
    And I remember the live SmoothLingua field "What colour is the field marker?"
    When I open SmoothLingua work "policy-routes"
    And I start observing SmoothLingua widget actions
    And I press "Ridge path"
    Then "Done step" should be available in SmoothLingua work "policy-ridge-step"
    And the browser should have requested a native SmoothLingua work variant
    And the SmoothLingua authored disclosures should be:
      | policy-ridge-script | true |
      | policy-key          | true |
    When I observe the SmoothLingua lesson preference requests
    And I toggle the SmoothLingua lesson setting "autoexpand"
    Then the SmoothLingua lesson settings should be "0000" and enabled
    And the SmoothLingua authored disclosures should be:
      | policy-note         | true  |
      | policy-script       | false |
      | policy-media        | false |
      | policy-key          | false |
      | policy-ridge-script | false |
    And the observed SmoothLingua preference writes should be:
      | autoexpand | 0 |
    When I toggle the SmoothLingua lesson setting "autoexpand"
    Then the SmoothLingua lesson settings should be "0100" and enabled
    And the SmoothLingua authored disclosures should be:
      | policy-key          | true |
      | policy-ridge-script | true |
    And the observed SmoothLingua preference writes should be:
      | autoexpand | 0 |
      | autoexpand | 1 |
    And the visible SmoothLingua field "What colour is the field marker?" should be the remembered DOM node
    When I reload the page
    And I open the SmoothLingua settings drawer
    Then the SmoothLingua lesson settings should be "0100" and enabled
    And the SmoothLingua authored disclosures should be:
      | policy-note   | true |
      | policy-script | true |
      | policy-media  | true |
      | policy-key    | true |
    And I should see "Field marker solution revealed after the accepted submission."
    When I open SmoothLingua work "policy-routes"
    And I start observing SmoothLingua widget actions
    And I press "Marsh path"
    Then "Done step" should be available in SmoothLingua work "policy-marsh-step"
    And the browser should have requested a native SmoothLingua work variant
    And the SmoothLingua authored disclosures should be:
      | policy-marsh-script | true |
      | policy-key          | true |
    And SmoothLingua has "1" submitted attempts for "robin" in activity "SLDP1"
