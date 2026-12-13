@mod @mod_smoothlingua @mod_smoothlingua_assignments
Feature: Navigate and manage SmoothLingua assignments in a course
  Background:
    Given the following "courses" exist:
      | shortname | fullname                 | format | numsections | initsections |
      | SL101     | Course navigation lab    | topics | 3           | 1            |
      | SL102     | Unrelated navigation lab | topics | 1           | 1            |
    And the following "users" exist:
      | username | firstname | lastname |
      | teacher  | Taylor    | Teacher  |
      | manager  | Margo     | Manager  |
      | robin    | Robin     | Learner  |
      | wren     | Wren      | Learner  |
    And the following "course enrolments" exist:
      | user    | course | role           |
      | teacher | SL101  | editingteacher |
      | manager | SL101  | manager        |
      | robin   | SL101  | student        |
      | wren    | SL101  | student        |
    And the following "groups" exist:
      | idnumber | name              | course |
      | nav-pair | Navigation pair   | SL101  |
      | other    | Other course pair | SL102  |
    And the following "group members" exist:
      | user  | group    |
      | robin | nav-pair |
      | wren  | nav-pair |
    And the following SmoothLingua lesson "Welcome lesson" is published in "SL101":
      | id      | parent | type     | title                |
      | welcome |        | speaking | Welcome talk         |
      | notes   |        | text     | Welcome course notes |
    And the SmoothLingua lesson "Welcome lesson" has group mode "Visible groups"

  @a1 @javascript
  Scenario Outline: Course managers navigate between assignments, groups and an activity
    Given I am on the "SL101" "Course" page logged in as "<actor>"
    When I navigate to "SmoothLingua assignments" in current page administration
    Then I should see "Speaking practice" in the "[role='main'] h2" "css_element"
    And I should see "Course navigation lab" in the ".page-context-header h1" "css_element"
    And the SmoothLingua assignments page should retain Moodle course "SL101"
    When I click on "[role='main'] .nav-tabs a[href*='/mod/smoothlingua/peerassignments.php?']" "css_element"
    Then I should see "Peer review" in the "[role='main'] h2" "css_element"
    And I should see "Course navigation lab" in the ".page-context-header h1" "css_element"
    And the SmoothLingua assignments page should retain Moodle course "SL101"
    And I should see "Navigation pair"
    When I follow "Groups"
    Then I should see "Navigation pair"
    And I should not see "Other course pair"
    When I am on the "SL101" "Course" page
    And I navigate to "SmoothLingua assignments" in current page administration
    And I click on "[role='main'] .nav-tabs a[href*='/mod/smoothlingua/peerassignments.php?']" "css_element"
    And I click on "[role='main'] .nav-tabs a[href*='/mod/smoothlingua/assignments.php?']" "css_element"
    And I follow "Welcome talk"
    Then I should see "Welcome lesson"
    And I should see "Welcome course notes"
    When I am on the "Welcome lesson" "smoothlingua activity editing" page
    And I expand all fieldsets
    Then the field "Group mode" matches value "Visible groups"
    And "Grouping" "select" should exist

    Examples:
      | actor   |
      | teacher |
      | manager |

  @a2
  Scenario Outline: The two assignment capabilities can be granted independently
    Given the following "users" exist:
      | username | firstname | lastname |
      | delegate | Dana      | Delegate |
    And the following "course enrolments" exist:
      | user     | course | role    |
      | delegate | SL101  | student |
    And the following "permission overrides" exist:
      | capability   | permission | role    | contextlevel | reference |
      | <capability> | Allow      | student | Course       | SL101     |
    And I am on the "SL101" "Course" page logged in as "delegate"
    When I navigate to "SmoothLingua assignments" in current page administration
    Then I should see "<title>" in the "[role='main'] h2" "css_element"
    And "a[href*='/mod/smoothlingua/<forbiddenpage>?']" "css_element" should not exist
    And "a[href*='/group/index.php?']" "css_element" should not exist
    When I save the permitted SmoothLingua "<allowed>" change
    And I open the SmoothLingua "<allowed>" assignments page for "SL101"
    Then I should see "<saved>" in the "<table>" "css_element"
    Then the SmoothLingua "<forbidden>" assignments request for "SL101" should deny access without revealing "Welcome talk,Navigation pair"

    Examples:
      | capability                             | title             | forbiddenpage       | allowed | forbidden | saved                | table                            |
      | mod/smoothlingua:manageassignments     | Speaking practice | peerassignments.php | speech  | peer      | Individual by choice | #smoothlingua-assignment-targets |
      | mod/smoothlingua:managepeerassignments | Peer review       | assignments.php     | peer    | speech    | Navigation pair      | #smoothlingua-peer-rules         |

  @a3
  Scenario Outline: Student and guest cannot read course management pages directly
    Given I am on the "SL101" "enrolment methods" page logged in as "admin"
    And I click on "Enable" "link" in the "Guest access" "table_row"
    When I am on the "SL101" "Course" page logged in as "<actor>"
    Then "SmoothLingua assignments" "link" should not exist
    And the SmoothLingua "speech" assignments request for "SL101" should deny access without revealing "Welcome talk,Navigation pair"
    And the SmoothLingua "peer" assignments request for "SL101" should deny access without revealing "Navigation pair,smoothlingua-peer-rules"
    And the SmoothLingua "peer" assignments request for "SL101" with management parameters should deny access without revealing "Navigation pair,smoothlingua-peer-rules"
    When I log out
    And I am on the "Welcome lesson" "smoothlingua activity" page logged in as "robin"
    Then I should see "Welcome course notes"

    Examples:
      | actor |
      | robin |
      | guest |

  @a4
  Scenario: Course path and assignment filters combine and distinguish initial and explicit individual mode
    Given Moodle section "1" in course "SL101" is named "Learning routes"
    And the following "activity" exists:
      | activity | subsection     |
      | course   | SL101          |
      | name     | Route workshop |
      | idnumber | route-workshop |
      | section  | 1              |
    And the following SmoothLingua lesson "Route lesson" is published in "SL101":
      | id      | parent | type     | title         |
      | routes  |        | variants | Route choices |
      | north   | routes | variant  | North route   |
      | south   | routes | variant  | South route   |
      | outside |        | speaking | Route talk    |
    And the SmoothLingua lesson "Route lesson" is moved to Moodle section "route-workshop"
    And I log in as "teacher"
    And I open the SmoothLingua "speech" assignments page for "SL101"
    When I set the field "Select Route choices" to "1"
    And I preview SmoothLingua "Set individual mode" in "Individual" mode for ""
    And I press "Apply changes"
    And I set the field "assignment-filter-sectionid" to "Learning routes"
    And I set the field "assignment-filter-mode" to "Individual"
    And I press "Filter"
    Then I should see "Route workshop" in the "#smoothlingua-assignment-targets" "css_element"
    And I should see "Route choices" in the "#smoothlingua-assignment-targets" "css_element"
    And I should see "Route talk" in the "#smoothlingua-assignment-targets" "css_element"
    And I should not see "Welcome talk" in the "#smoothlingua-assignment-targets" "css_element"
    When I set the field "assignment-filter-subsectionid" to "Route workshop"
    And I set the field "assignment-filter-lessonid" to "Route lesson"
    And I set the field "assignment-filter-kind" to "Variants"
    And I set the field "assignment-filter-state" to "Individual by choice"
    And I press "Filter"
    Then I should see "North route" in the "#smoothlingua-assignment-targets" "css_element"
    And I should see "South route" in the "#smoothlingua-assignment-targets" "css_element"
    And I should not see "Route talk" in the "#smoothlingua-assignment-targets" "css_element"
    When I set the field "assignment-filter-state" to "Individual by default"
    And I press "Filter"
    Then I should see "No assignment targets match the current filters."
    And "#smoothlingua-assignment-targets" "css_element" should not exist
    When I follow "Reset filters"
    And I set the field "assignment-filter-sectionid" to "General"
    And I press "Filter"
    Then I should see "Welcome talk" in the "#smoothlingua-assignment-targets" "css_element"
    And I should not see "Route choices" in the "#smoothlingua-assignment-targets" "css_element"

  @a5 @javascript @accessibility
  Scenario: Keyboard selection and pagination stay within the current permitted catalogue page
    Given the following SmoothLingua lesson "Pagination lesson" is published in "SL101":
      | id       | parent | type     | title    | count |
      | practice |        | speaking | Practice | 39    |
    And the following SmoothLingua lesson "Hidden lesson" is published in "SL101":
      | id     | parent | type     | title            |
      | hidden |        | speaking | Hidden catalogue |
    And the SmoothLingua lesson "Hidden lesson" is hidden in Moodle
    And the following "permission overrides" exist:
      | capability                         | permission | role           | contextlevel | reference |
      | moodle/course:viewhiddenactivities | Prohibit   | editingteacher | Course       | SL101     |
    And I log in as "teacher"
    And I open the SmoothLingua "speech" assignments page for "SL101"
    And I set the field "assignment-filter-kind" to "Speaking task"
    And I press "Filter"
    Then "#smoothlingua-assignment-targets th[scope='col']" "css_element" should exist
    And "#assignment-operation" "css_element" should exist in the "//fieldset[legend[normalize-space(.)='Select assignment targets']]" "xpath_element"
    And "#assignment-filter-lessonid option" "css_element" should exist
    And I should not see "Hidden lesson" in the "#assignment-filter-lessonid" "css_element"
    And I should not see "Hidden catalogue"
    And "a[href*='page=2']" "css_element" should not exist in the ".pagination" "css_element"
    When I set the focus on the "Select Practice 01" "checkbox"
    And I press the space key
    Then the focused element is "Select Practice 01" "checkbox"
    When I press the tab key
    Then the focused element is "Practice 01" "link"
    When I press the tab key
    Then the focused element is "Select Practice 02" "checkbox"
    When I press the space key
    Then I should see "2" in the "#smoothlingua-selection-count [data-selected-count]" "css_element"
    When I click on "li[data-page-number='2'] > a[href*='page=1']" "css_element" in the "nav.pagination" "css_element"
    Then the url should match "[?&]page=1(?:&|$)"
    And I should see "0" in the "#smoothlingua-selection-count [data-selected-count]" "css_element"
    And the field "assignment-filter-kind" matches value "Speaking task"
    And I should not see "Practice 01" in the "#smoothlingua-assignment-targets" "css_element"
    And I should see "Practice 39" in the "#smoothlingua-assignment-targets" "css_element"
    When I set the focus on the "Select Practice 39" "checkbox"
    And I press the space key
    Then I should see "1" in the "#smoothlingua-selection-count [data-selected-count]" "css_element"
    When I set the field "assignment-filter-lessonid" to "Pagination lesson"
    And I press "Filter"
    Then I should see "Practice 01" in the "#smoothlingua-assignment-targets" "css_element"
    And I should see "0" in the "#smoothlingua-selection-count [data-selected-count]" "css_element"

  @a6
  Scenario: Forced separate groups let a restricted teacher add a visible link without disclosing a hidden one
    Given the following "courses" exist:
      | shortname | fullname         | format | groupmode | groupmodeforce |
      | SL103     | Forced group lab | topics | 1         | 1              |
    And the following "users" exist:
      | username | firstname | lastname |
      | limited  | Lane      | Limited  |
      | jay      | Jay       | Learner  |
      | lee      | Lee       | Private  |
    And the following "course enrolments" exist:
      | user    | course | role           |
      | teacher | SL103  | editingteacher |
      | limited | SL103  | teacher        |
      | robin   | SL103  | student        |
      | wren    | SL103  | student        |
      | jay     | SL103  | student        |
      | lee     | SL103  | student        |
    And the following "permission overrides" exist:
      | capability                             | permission | role    | contextlevel | reference |
      | mod/smoothlingua:manageassignments     | Allow      | teacher | Course       | SL103     |
      | mod/smoothlingua:managepeerassignments | Allow      | teacher | Course       | SL103     |
      | moodle/site:accessallgroups            | Prohibit   | teacher | Course       | SL103     |
    And the following "groups" exist:
      | idnumber  | name            | course |
      | own       | Workshop pair   | SL103  |
      | hidden    | Private pair    | SL103  |
      | elsewhere | Out of grouping | SL103  |
    And the following "group members" exist:
      | user    | group     |
      | robin   | own       |
      | wren    | own       |
      | limited | own       |
      | jay     | hidden    |
      | lee     | hidden    |
      | robin   | elsewhere |
      | lee     | elsewhere |
      | limited | elsewhere |
    And the following "groupings" exist:
      | course | idnumber | name         |
      | SL103  | inside   | Workshop set |
    And the following "grouping groups" exist:
      | grouping | group  |
      | inside   | own    |
      | inside   | hidden |
    And the following SmoothLingua lesson "Group practice" is published in "SL103":
      | id   | parent | type     | title         |
      | talk |        | speaking | Workshop talk |
    And the SmoothLingua lesson "Group practice" has group mode "Visible groups"
    And the SmoothLingua lesson "Group practice" uses Moodle grouping "Workshop set"
    And I log in as "teacher"
    And I open the SmoothLingua "speech" assignments page for "SL103"
    And I set the field "Select Workshop talk" to "1"
    And I preview SmoothLingua "Add groups" in "Pair" mode for "Private pair"
    And I press "Apply changes"
    And I log out
    And I log in as "limited"
    When I open the SmoothLingua "speech" assignments page for "SL103"
    Then I should see "Workshop pair"
    And I should not see "Private pair"
    And I should not see "Out of grouping"
    And I should not see "Lee Private"
    When I open the SmoothLingua "peer" assignments page for "SL103"
    And I follow "Section: General"
    And I follow "Lesson: Group practice"
    Then I should see "Workshop pair"
    And I should not see "Private pair"
    And I should not see "Out of grouping"
    And I should not see "Lee Private"
    When I open the SmoothLingua "speech" assignments page for "SL103"
    And I set the field "Select Workshop talk" to "1"
    And I preview SmoothLingua "Add groups" in "Pair" mode for "Workshop pair"
    And I press "Apply changes"
    And I set the field "Select Workshop talk" to "1"
    And I preview SmoothLingua "Replace groups" in "Pair" mode for "Workshop pair"
    Then "Apply changes" "button" should not exist
    And I should see "The requested change would affect groups you cannot manage."
    And I should not see "Private pair"
    When I log out
    And I log in as "teacher"
    And I open the SmoothLingua "speech" assignments page for "SL103"
    Then I should see "Workshop pair" in the "#smoothlingua-assignment-targets" "css_element"
    And I should see "Private pair" in the "#smoothlingua-assignment-targets" "css_element"
