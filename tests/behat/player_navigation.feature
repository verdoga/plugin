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

  @javascript
  Scenario: Enter from the course, follow the block drawer and return through the course contents link
    Given the SmoothLingua navigation lesson with title "Lesson Pine" is published as "Activity Maple" in course "CEDAR"
    And I am on the "CEDAR" "course" page logged in as "robin"
    When I follow "Activity Maple"
    Then "//h1[count(//h1)=1 and normalize-space(.)='Activity Maple']" "xpath_element" should be visible
    And "//h2[normalize-space(.)='Lesson Pine']" "xpath_element" should be visible
    And I should see "Under the canopy"
    And "//h3[@tabindex='-1' and normalize-space(.)='Page Birch']" "xpath_element" should be visible
    And the field "Lesson pages" matches value "Page Birch"
    And "//select[@name='jump']/ancestor::form[@method='post' and contains(@action,'/course/jumpto.php')]" "xpath_element" should exist
    And "form[action$='/course/jumpto.php'] input[type='submit'][value='Go']" "css_element" should be visible
    And I should see "0 of 2 practice pages completed" in the "[role='main']" "css_element"
    And I click on "Close block drawer" "button"
    And "Open block drawer" "button" should be visible
    And I click on "Open block drawer" "button"
    And ".block_smoothlingua_toc nav a[aria-current='page']" "css_element" should be visible
    And I should see "Page Birch" in the ".block_smoothlingua_toc a[aria-current='page']" "css_element"
    And "//*[contains(@class,'block_smoothlingua_toc')]//nav[count(.//a[@aria-current='page'])=1]" "xpath_element" should exist
    And I should see "0 of 2 practice pages completed" in the ".block_smoothlingua_toc" "css_element"
    And "Page Birch" "link" should appear before "Page 2" "link" in the ".block_smoothlingua_toc" "css_element"
    And I click on "Page 2" "link" in the ".block_smoothlingua_toc" "css_element"
    And the url should match "/mod/smoothlingua/view\.php\?.*page=b496b00c86dd77e7b77bf8751d706f30109b2e6b927fd0d23151df72e9729ff7"
    And "//h3[normalize-space(.)='Page 2']" "xpath_element" should be visible
    And the field "Lesson pages" matches value "Page 2"
    And I should see "Page 2" in the ".block_smoothlingua_toc a[aria-current='page']" "css_element"
    And I click on "Go to contents" "link" in the "[role='main']" "css_element"
    And the url should match "/course/view\.php\?id=[0-9]+"
    And "//h1[normalize-space(.)='Course Cedar']" "xpath_element" should be visible

  @javascript
  Scenario Outline: Boost preserves the published lesson title or falls back to the activity name
    Given the SmoothLingua navigation lesson with title "<title>" is published as "Activity Maple" in course "CEDAR"
    When I am on the "maple" "activity" page logged in as "robin"
    Then "//h2[normalize-space(.)='<heading>']" "xpath_element" should be visible
    And "//h3[normalize-space(.)='Page Birch']" "xpath_element" should be visible
    And I set the field "Lesson pages" to "0"
    And I click on "form[action$='/course/jumpto.php'] input[type='submit'][value='Go']" "css_element"
    And "//h3[normalize-space(.)='0']" "xpath_element" should be visible
    And the field "Lesson pages" matches value "0"
    And "//h2[normalize-space(.)='<heading>']" "xpath_element" should be visible

    Examples:
      | title                 | heading               |
      | 0                     | 0                     |
      |                       | Activity Maple        |
      | Unit &#65; & <b>H</b> | Unit &#65; & <b>H</b> |

  @javascript
  Scenario Outline: Boost uses the course heading in the single activity course format
    Given the following "courses" exist:
      | fullname     | shortname | format         | activitytype |
      | Course Hazel | HAZEL     | singleactivity | smoothlingua |
    And the following "course enrolments" exist:
      | user  | course | role    |
      | robin | HAZEL  | student |
    And the SmoothLingua navigation lesson with title "<title>" is published as "Activity Maple" in course "HAZEL"
    When I am on the "HAZEL" "course" page logged in as "robin"
    Then "//h1[count(//h1)=1 and normalize-space(.)='Course Hazel']" "xpath_element" should be visible
    And the browser accessibility tree should expose the heading "<title>" at level "2"
    And the browser accessibility tree should expose the heading "Page Birch" at level "3"
    And I set the field "Lesson pages" to "0"
    And I click on "form[action$='/course/jumpto.php'] input[type='submit'][value='Go']" "css_element"
    And the browser accessibility tree should expose the heading "<title>" at level "2"
    And the browser accessibility tree should expose the heading "0" at level "3"

    Examples:
      | title       |
      | Lesson Pine |
      | 0           |

  @javascript
  Scenario Outline: A direct page ID and a page locator open the same native player
    Given the SmoothLingua navigation lesson with title "Lesson Pine" is published as "Activity Maple" in course "CEDAR"
    And I log in as "robin"
    When I open "Activity Maple" with the SmoothLingua page query "<query>"
    Then "//h3[normalize-space(.)='Page 2']" "xpath_element" should be visible
    And the field "Lesson pages" matches value "Page 2"
    And "Exercise Elm" "button" should be visible
    And "[role='main'] .nav-pills" "css_element" should not exist
    And "[role='main'] pre" "css_element" should not exist
    And I set the field "Lesson pages" to "Quiet page"
    And I click on "form[action$='/course/jumpto.php'] input[type='submit'][value='Go']" "css_element"
    And "//h3[normalize-space(.)='Quiet page']" "xpath_element" should be visible
    And I should see "This page has no content."
    And I should not see "The current filter hides all materials on this page."

    Examples:
      | query                                                                 |
      | pageid=Birch%20%2B%2F%252B                                            |
      | page=b496b00c86dd77e7b77bf8751d706f30109b2e6b927fd0d23151df72e9729ff7 |

  @javascript @accessibility
  Scenario: Skip to the page and operate disclosures using the keyboard
    Given the SmoothLingua navigation lesson with title "Lesson Pine" is published as "Activity Maple" in course "CEDAR"
    And I am on the "maple" "activity" page logged in as "robin"
    And I set the focus on the "Skip to lesson content" "link"
    When I press the enter key
    Then the focused element is "//h3[@tabindex='-1' and normalize-space(.)='Page Birch']" "xpath_element"
    And the browser accessibility tree should expose the heading "Note" at level "5"
    And I should see "A note before practice."
    And "//h5//button[@aria-expanded='true' and normalize-space(.)='Note']" "xpath_element" should be visible
    And I set the focus on the "Note" "button"
    And I press the space key
    And "//*[@hidden and @id=//h5//button[normalize-space(.)='Note']/@aria-controls]" "xpath_element" should exist
    And I should not see "A note before practice."
    And the focused element is "Note" "button"
    And I press the enter key
    And I should see "A note before practice."
    And the browser accessibility tree should expose the heading "Exercise Oak" at level "4"
    And the browser accessibility tree should omit the heading "Step one"
    And I set the focus on the "Exercise Oak" "button"
    And I press the enter key
    And the browser accessibility tree should expose the heading "Step one" at level "5"
    And the browser accessibility tree should expose the heading "Positions" at level "6"
    And I should not see "Look for a second leaf."
    And I should not see "Look at the leaf margins."
    And I click on "Hint" "button"
    And I should see "Look at the leaf margins."
    And I set the focus on the "Hint" "button"
    And I click on "Exercise Oak" "button"
    And the focused element is "Exercise Oak" "button"
    And the browser accessibility tree should omit the heading "Positions"
    And the browser accessibility tree should omit the heading "Hint"
    And I should see "Exercise Oak closed." in the "[data-sl-status][role='status'][aria-live='polite'][aria-atomic='true']" "css_element"
    And I press the enter key
    And I should see "Look at the leaf margins."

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
    And I set the field "Lesson pages" to "Page 2"
    And I click on "form[action$='/course/jumpto.php'] input[type='submit'][value='Go']" "css_element"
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
    Then I should see "1 of 2 practice pages completed" in the "[role='main']" "css_element"
    And the "Lesson pages" select box should contain "Page 2 (Completed)"
    And "//*[contains(@class,'block_smoothlingua_toc')]//li[.//a[contains(.,'Page 2')] and contains(.,'Completed')]" "xpath_element" should exist
    And I should see "Peer review pending" in the "//*[@data-sl-entry='exercise'][.//button[contains(normalize-space(.),'Exercise Oak')]]" "xpath_element"
    And I open SmoothLingua work "oak"
    And I open SmoothLingua information for "oak"
    And SmoothLingua review stage "Teacher review" shows "Waiting"
    And I should not see "Peer review" in the "//*[@data-sl-entry='exercise'][.//button[contains(normalize-space(.),'Exercise Ash')]]" "xpath_element"
    And I should not see "Teacher review" in the "//*[@data-sl-entry='exercise'][.//button[contains(normalize-space(.),'Exercise Ash')]]" "xpath_element"
    When I set the field "Hide completed" to "1"
    Then "Exercise Oak" "button" should not be visible
    And the browser accessibility tree should omit the heading "Note"
    And I should not see "A note before practice."
    And I should see "Between the exercises."
    And "Exercise Ash" "button" should be visible
    And I should not see "After both exercises."
    And the focused element is "Hide completed" "checkbox"
    And I set the field "Lesson pages" to "Page 2 (Completed)"
    And I click on "form[action$='/course/jumpto.php'] input[type='submit'][value='Go']" "css_element"
    And the field "Hide completed" matches value "1"
    And I should see "The current filter hides all materials on this page."
    And "Exercise Elm" "button" should not be visible
    And I set the field "Hide completed" to "0"
    And I should see "Peer review completed"
    And I should see "Teacher review pending"
    And I log out
    And I am on the "maple" "activity" page logged in as "wren"
    And I should see "0 of 2 practice pages completed" in the "[role='main']" "css_element"
    And the "Lesson pages" select box should not contain "Page 2 (Completed)"
    And I should not see "Peer review pending"
    And I should not see "Teacher review pending"
    And the SmoothLingua learning state in "Activity Maple" should match the recorded state

  @javascript
  Scenario: Display preferences survive a course return and a new login and belong to one learner
    Given the SmoothLingua navigation lesson with title "Lesson Pine" is published as "Activity Maple" in course "CEDAR"
    And I am on the "maple" "activity" page logged in as "robin"
    And the field "Hide completed" matches value "0"
    And the field "Automatically expand cards" matches value "0"
    When I set the field "Automatically expand cards" to "1"
    And I set the field "Hide completed" to "1"
    And I set the field "Lesson pages" to "0"
    And I click on "form[action$='/course/jumpto.php'] input[type='submit'][value='Go']" "css_element"
    Then I should see "Only theory on this page."
    And I click on "Go to contents" "link" in the "[role='main']" "css_element"
    And I log out
    And I am on the "maple" "activity" page logged in as "robin"
    And the field "Hide completed" matches value "1"
    And the field "Automatically expand cards" matches value "1"
    And the browser accessibility tree should expose the heading "Step one" at level "5"
    And I should see "Look at the leaf margins."
    And the browser accessibility tree should omit the heading "Step two"
    And I should not see "Look for a second leaf."
    And I should not see "After both exercises."
    And I log out
    And I am on the "maple" "activity" page logged in as "wren"
    And the field "Hide completed" matches value "0"
    And the field "Automatically expand cards" matches value "0"
    And the browser accessibility tree should omit the heading "Step one"
    And I should see "After both exercises."

  @javascript @accessibility
  Scenario: A narrow viewport keeps the page switcher usable and supports keyboard navigation between free variants
    Given the SmoothLingua navigation lesson with title "Lesson Pine" is published as "Activity Maple" in course "CEDAR"
    And I change viewport size to "320x800" without runtime scaling
    And I am on the "maple" "activity" page logged in as "robin"
    And I close block drawer if open
    And I should see "0 of 2 practice pages completed" in the "[role='main']" "css_element"
    When I set the field "Lesson pages" to "Routes"
    And I click on "form[action$='/course/jumpto.php'] input[type='submit'][value='Go']" "css_element"
    Then "//h3[normalize-space(.)='Routes']" "xpath_element" should be visible
    And I should not see "Walk east."
    And I should not see "Walk west."
    And I set the focus on the "//*[@role='tab' and normalize-space(.)='East']" "xpath_element"
    And I press the right key
    And the focused element is "//*[@role='tab' and @aria-selected='true' and normalize-space(.)='West']" "xpath_element"
    And I should see "Walk west."
    And I should not see "Walk east."
    And I press the end key
    And the focused element is "//*[@role='tab' and @aria-selected='true' and normalize-space(.)='North']" "xpath_element"
    And I should see "Walk north."
    And I press the right key
    And the focused element is "//*[@role='tab' and @aria-selected='true' and normalize-space(.)='East']" "xpath_element"
    And I should see "Walk east."
    And I press the tab key
    And the focused element is "//*[@role='tabpanel' and not(@hidden) and contains(.,'Walk east.')]" "xpath_element"
    And I click on "Go to contents" "link" in the "[role='main']" "css_element"
    And the url should match "/course/view\.php\?id=[0-9]+"

  Scenario: The page switcher submits to Moodle with JavaScript off
    Given the SmoothLingua navigation lesson with title "Lesson Pine" is published as "Activity Maple" in course "CEDAR"
    And I am on the "maple" "activity" page logged in as "robin"
    And the field "Lesson pages" matches value "Page Birch"
    When I set the field "Lesson pages" to "Page 2"
    And I click on "form[action$='/course/jumpto.php'] input[type='submit'][value='Go']" "css_element"
    Then "//h3[normalize-space(.)='Page 2']" "xpath_element" should exist
    And the field "Lesson pages" matches value "Page 2"
    And the url should match "/mod/smoothlingua/view\.php\?.*page=b496b00c86dd77e7b77bf8751d706f30109b2e6b927fd0d23151df72e9729ff7"
    And I click on "Go to contents" "link" in the "[role='main']" "css_element"
    And the url should match "/course/view\.php\?id=[0-9]+"

  @javascript
  Scenario: A completed later exercise hides only its preceding theory and the page tail
    Given the SmoothLingua navigation lesson with title "Lesson Pine" is published as "Activity Maple" in course "CEDAR"
    And the following SmoothLingua exercise attempts exist in "Activity Maple" using "complete-later-exercise"
    And I am on the "maple" "activity" page logged in as "robin"
    And SmoothLingua work "oak" should be not completed
    And SmoothLingua work "ash" should be completed
    When I set the field "Hide completed" to "1"
    Then I should see "A note before practice."
    And "Exercise Oak" "button" should be visible
    And I should not see "Between the exercises."
    And "Exercise Ash" "button" should not be visible
    And I should not see "After both exercises."
    And I set the field "Hide completed" to "0"
    And I should see "Between the exercises."
    And "Exercise Ash" "button" should be visible
    And I should see "After both exercises."
