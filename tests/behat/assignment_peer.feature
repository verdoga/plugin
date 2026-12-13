@mod @mod_smoothlingua @mod_smoothlingua_assignments
Feature: Manage and inspect inherited peer review rules in SmoothLingua
  Background:
    Given the following "courses" exist:
      | shortname | fullname      | format | numsections | initsections |
      | PEER      | Peer workshop | topics | 2           | 1            |
    And the following "users" exist:
      | username | firstname | lastname |
      | teacher  | Taylor    | Teacher  |
      | robin    | Robin     | Learner  |
      | wren     | Wren      | Learner  |
      | jay      | Jay       | Learner  |
      | lee      | Lee       | Learner  |
    And the following "course enrolments" exist:
      | user    | course | role           |
      | teacher | PEER   | editingteacher |
      | robin   | PEER   | student        |
      | wren    | PEER   | student        |
      | jay     | PEER   | student        |
      | lee     | PEER   | student        |
    And the following "groups" exist:
      | idnumber | name        | course |
      | alder    | Pair Alder  | PEER   |
      | twin     | Alder Twins | PEER   |
      | birch    | Pair Birch  | PEER   |
      | cedar    | Pair Cedar  | PEER   |
    And the following "group members" exist:
      | user  | group |
      | robin | alder |
      | wren  | alder |
      | robin | twin  |
      | wren  | twin  |
      | robin | birch |
      | jay   | birch |
      | robin | cedar |
      | lee   | cedar |
    And Moodle section "1" in course "PEER" is named "Review section"
    And the following "activity" exists:
      | activity | subsection    |
      | course   | PEER          |
      | name     | Review studio |
      | idnumber | review-studio |
      | section  | 1             |
    And the following SmoothLingua lesson "Review lesson" is published in "PEER":
      | id      | parent | type      | title              | answer |
      | brief   |        | speaking  | Review briefing    |        |
      | block   |        | variants  | Review routes      |        |
      | east    | block  | variant   | East route         |        |
      | task    | east   | task      | Compass task       |        |
      | field   | task   | question  | Enter compass code | north  |
      | answers | task   | answerKey | Compass key        |        |
      | west    | block  | variant   | West route         |        |
      | near    | west   | task      | Map task           |        |
      | map     | near   | question  | Enter map code     | west   |
    And the SmoothLingua lesson "Review lesson" has group mode "Visible groups"
    And the SmoothLingua lesson "Review lesson" is moved to Moodle section "review-studio"
    And I log in as "teacher"
    And I open the SmoothLingua "peer" assignments page for "PEER"

  @q1
  Scenario: The closest rule for each pair follows the Moodle hierarchy without JavaScript
    Given I use "Add" for SmoothLingua peer group "Pair Alder"
    And I use "Add" for SmoothLingua peer group "Pair Birch"
    And I follow "Section: Review section"
    And I use "Exclude" for SmoothLingua peer group "Pair Birch"
    And I follow "Subsection: Review studio"
    And I use "Add" for SmoothLingua peer group "Pair Birch"
    And I follow "Lesson: Review lesson"
    And I use "Exclude" for SmoothLingua peer group "Pair Alder"
    And I follow "Variants: Review routes"
    And I follow "Task: Compass task"
    When I use "Add" for SmoothLingua peer group "Pair Cedar"
    Then I should see "Course: Peer workshop" in the "#smoothlingua-peer-path" "css_element"
    And I should see "Section: Review section" in the "#smoothlingua-peer-path" "css_element"
    And I should see "Subsection: Review studio" in the "#smoothlingua-peer-path" "css_element"
    And I should see "Lesson: Review lesson" in the "#smoothlingua-peer-path" "css_element"
    And I should see "Variants: Review routes" in the "#smoothlingua-peer-path" "css_element"
    And the following should exist in the "smoothlingua-peer-rules" table:
      | Pair       | Effective rule     | Inherited rule            |
      | Pair Alder | Exclude            | Lesson: Review lesson     |
      | Pair Birch | Add                | Subsection: Review studio |
      | Pair Cedar | Task: Compass task | None                      |
    When I follow "Variants: Review routes"
    And I follow "Task: Map task"
    Then the following should exist in the "smoothlingua-peer-rules" table:
      | Pair       | Effective rule            |
      | Pair Alder | Exclude                   |
      | Pair Birch | Subsection: Review studio |
    And I should not see "Pair Cedar" in the "#smoothlingua-peer-rules" "css_element"
    When I follow "Lesson: Review lesson"
    And I use "Remove local rule" for SmoothLingua peer group "Pair Alder"
    And I follow "Variants: Review routes"
    And I follow "Task: Compass task"
    Then the following should exist in the "smoothlingua-peer-rules" table:
      | Pair       | Effective rule            |
      | Pair Alder | Course: Peer workshop     |
      | Pair Birch | Subsection: Review studio |
      | Pair Cedar | Task: Compass task        |

  @q2
  Scenario: Blocks and child work have independent rules for groups with equal membership
    Given I use "Add" for SmoothLingua peer group "Pair Alder"
    And I use "Add" for SmoothLingua peer group "Pair Birch"
    And I follow "Section: Review section"
    And I follow "Subsection: Review studio"
    And I follow "Lesson: Review lesson"
    And I follow "Variants: Review routes"
    When I use "Exclude" for SmoothLingua peer group "Pair Birch"
    And I use "Add" for SmoothLingua peer group "Pair Cedar"
    Then the following should exist in the "smoothlingua-peer-rules" table:
      | Pair       | Local rule | Effective rule          |
      | Pair Alder | None       | Course: Peer workshop   |
      | Pair Birch | Exclude    | Variants: Review routes |
      | Pair Cedar | Add        | Variants: Review routes |
    When I follow "Task: Compass task"
    And I use "Exclude" for SmoothLingua peer group "Pair Alder"
    And I use "Add" for SmoothLingua peer group "Alder Twins"
    Then the following should exist in the "smoothlingua-peer-rules" table:
      | Pair        | Local rule | Effective rule          |
      | Pair Alder  | Exclude    | Task: Compass task      |
      | Alder Twins | Add        | Task: Compass task      |
      | Pair Cedar  | None       | Variants: Review routes |
    And "Task: Enter compass code" "link" should not exist
    And "Task: Compass key" "link" should not exist
    When I follow "Variants: Review routes"
    Then the following should exist in the "smoothlingua-peer-rules" table:
      | Pair       | Local rule | Effective rule          |
      | Pair Alder | None       | Course: Peer workshop   |
      | Pair Birch | Exclude    | Variants: Review routes |
      | Pair Cedar | Add        | Variants: Review routes |
    And I should not see "Alder Twins" in the "#smoothlingua-peer-rules" "css_element"

  @q3
  Scenario: Moving a lesson changes inherited rules and invalidates the old scope form immediately
    Given the following SmoothLingua lesson "General reference" is published in "PEER":
      | id        | parent | type     | title             |
      | reference |        | speaking | General reference |
    And I open the SmoothLingua "peer" assignments page for "PEER"
    And I follow "Section: General"
    And I use "Add" for SmoothLingua peer group "Pair Cedar"
    And I follow "Course: Peer workshop"
    And I follow "Section: Review section"
    And I use "Add" for SmoothLingua peer group "Pair Alder"
    And I follow "Subsection: Review studio"
    And I follow "Lesson: Review lesson"
    And I use "Add" for SmoothLingua peer group "Pair Birch"
    And I follow "Variants: Review routes"
    And I follow "Task: Compass task"
    And I use "Add" for SmoothLingua peer group "Alder Twins"
    And I remember the SmoothLingua form for button "Exclude" in the row for "Pair Alder"
    When the SmoothLingua lesson "Review lesson" is moved to Moodle section "0"
    And I resend the remembered SmoothLingua form
    Then I should see "The rule has changed. Review the current rule and try again."
    And I should see "Section: General" in the "#smoothlingua-peer-path" "css_element"
    And I should not see "Review studio" in the "#smoothlingua-peer-path" "css_element"
    And the following should exist in the "smoothlingua-peer-rules" table:
      | Pair        | Effective rule        |
      | Pair Birch  | Lesson: Review lesson |
      | Pair Cedar  | Section: General      |
      | Alder Twins | Task: Compass task    |
    And I should not see "Pair Alder" in the "#smoothlingua-peer-rules" "css_element"
    When I open the SmoothLingua "speech" assignments page for "PEER"
    Then I should see "General / Review lesson" in the "#smoothlingua-assignment-targets" "css_element"
    And I should not see "Review studio" in the "#smoothlingua-assignment-targets" "css_element"

  @q4
  Scenario: Preview applicability with different Moodle groupings and a changing pair
    Given the following SmoothLingua lesson "Other review lesson" is published in "PEER":
      | id    | parent | type     | title             |
      | other |        | speaking | Other review talk |
    And the SmoothLingua lesson "Other review lesson" has group mode "Visible groups"
    And the following "groupings" exist:
      | course | idnumber   | name       |
      | PEER   | review-set | Review set |
      | PEER   | other-set  | Other set  |
    And the following "grouping groups" exist:
      | grouping   | group |
      | review-set | alder |
      | other-set  | cedar |
    And the SmoothLingua lesson "Review lesson" uses Moodle grouping "Review set"
    And the SmoothLingua lesson "Other review lesson" uses Moodle grouping "Other set"
    And I open the SmoothLingua "peer" assignments page for "PEER"
    When I use "Add" for SmoothLingua peer group "Pair Alder"
    Then the following should exist in the "smoothlingua-peer-rules" table:
      | Pair       | Applicability         | Effective rule        |
      | Pair Alder | Depends on the lesson | Course: Peer workshop |
    When I click on "Review lesson" "link" in the "#smoothlingua-peer-preview-lessons" "css_element"
    Then the following should exist in the "smoothlingua-peer-rules" table:
      | Pair       | Applicability | Effective rule        |
      | Pair Alder | Applicable    | Course: Peer workshop |
    When I click on "Other review lesson" "link" in the "#smoothlingua-peer-preview-lessons" "css_element"
    Then the following should exist in the "smoothlingua-peer-rules" table:
      | Pair       | Applicability                   | Effective rule        |
      | Pair Alder | outside the applicable grouping | Course: Peer workshop |
    Given the following "group members" exist:
      | user | group |
      | jay  | alder |
    When I click on "Review lesson" "link" in the "#smoothlingua-peer-preview-lessons" "css_element"
    Then the following should exist in the "smoothlingua-peer-rules" table:
      | Pair       | Applicability                                   |
      | Pair Alder | A pair needs exactly two eligible participants. |
    When Moodle group "alder" is deleted from course "PEER"
    And I open the SmoothLingua "peer" assignments page for "PEER"
    Then I should see "Unavailable group" in the "#smoothlingua-peer-rules" "css_element"
    And I should not see "Pair Alder" in the "#smoothlingua-peer-rules" "css_element"
    And I should not see "Wren Learner" in the "#smoothlingua-peer-rules" "css_element"
    When I click on "Remove local rule" "button" in the "#smoothlingua-peer-rules" "css_element"
    Then I should see "There are no rules for this scope."

  @q5
  Scenario: Peer rules and review queues respect independent review settings and reviewer permissions
    Given SmoothLingua course "PEER" has teacher review "1" and peer review "0"
    And I open the SmoothLingua "peer" assignments page for "PEER"
    Then I should see "Peer review is off. Saved rules remain editable and do not apply to new work."
    And the SmoothLingua course navigation should include "reviewsettings.php,reviewqueue.php?stage=teacher"
    And the SmoothLingua course navigation should omit "reviewqueue.php?stage=peer"
    When I use "Add" for SmoothLingua peer group "Pair Alder"
    Then I should see "Rule saved."
    And "#smoothlingua-peer-rules" "css_element" should exist
    And "[role='switch']" "css_element" should not exist in the "[role='main']" "css_element"
    And "a[href*='workhistory.php']" "css_element" should not exist in the "[role='main']" "css_element"
    When I open the SmoothLingua teacher queue for "PEER"
    Then I should see "Teacher review queue" in the "[role='main'] h2" "css_element"
    And the SmoothLingua queued reviews are ""
    When I open SmoothLingua review settings for "PEER"
    Then the field "Enable peer review" matches value "0"
    And the field "Enable teacher review" matches value "1"
    Given the following "courses" exist:
      | shortname | fullname             | format |
      | ACTIVE    | Active peer workshop | topics |
    And the following "course enrolments" exist:
      | user    | course | role           |
      | teacher | ACTIVE | editingteacher |
      | robin   | ACTIVE | student        |
      | wren    | ACTIVE | student        |
    And the following "groups" exist:
      | idnumber    | name        | course |
      | active-pair | Active pair | ACTIVE |
    And the following "group members" exist:
      | user  | group       |
      | robin | active-pair |
      | wren  | active-pair |
    And the following SmoothLingua lesson "Active review lesson" is published in "ACTIVE":
      | id   | parent | type     | title       |
      | talk |        | speaking | Active talk |
    And SmoothLingua course "ACTIVE" has teacher review "0" and peer review "1"
    When I open the SmoothLingua "peer" assignments page for "ACTIVE"
    And I follow "Section: General"
    And I follow "Lesson: Active review lesson"
    And I use "Add" for SmoothLingua peer group "Active pair"
    Then I should see "Peer review is on."
    And the following should exist in the "smoothlingua-peer-rules" table:
      | Pair        | Local rule | Applicability |
      | Active pair | Add        | Applicable    |
    When I open SmoothLingua review settings for "ACTIVE"
    Then the field "Enable peer review" matches value "1"
    And the field "Enable teacher review" matches value "0"
    When I log out
    And I am on the "ACTIVE" "course" page logged in as "robin"
    Then the SmoothLingua course navigation should include "reviewqueue.php?stage=peer"
    And the SmoothLingua course navigation should omit "reviewsettings.php,reviewqueue.php?stage=teacher"
    When I open the SmoothLingua peer queue for "ACTIVE"
    Then I should see "Peer review queue" in the "[role='main'] h2" "css_element"
    And the SmoothLingua queued reviews are ""
    And the SmoothLingua review settings for "ACTIVE" should deny access
    And the SmoothLingua teacher queue for "ACTIVE" should deny access

  @q6
  Scenario: Repeat publication preserves stable rules and reports the previous work separately
    Given I use "Add" for SmoothLingua peer group "Pair Alder"
    And I follow "Section: Review section"
    And I follow "Subsection: Review studio"
    And I follow "Lesson: Review lesson"
    And I follow "Variants: Review routes"
    And I follow "Task: Compass task"
    And I remember the SmoothLingua form for button "Add" in the row for "Alder Twins"
    And I use "Add" for SmoothLingua peer group "Alder Twins"
    When I resend the remembered SmoothLingua form
    Then I should see "Rule unchanged."
    And I should see "1" occurrences of "Alder Twins" in the "#smoothlingua-peer-rules" "css_element"
    When I follow "Variants: Review routes"
    And I follow "Task: Map task"
    And I use "Add" for SmoothLingua peer group "Pair Birch"
    And the following SmoothLingua lesson "Review lesson" is published in "PEER":
      | id      | parent | type     | title              | answer |
      | brief   |        | speaking | Review briefing    |        |
      | block   |        | variants | Review routes      |        |
      | east    | block  | variant  | East route         |        |
      | task    | east   | task     | Updated compass    |        |
      | field   | task   | question | Enter compass code | north  |
      | west    | block  | variant  | West route         |        |
      | fresh   | west   | task     | Fresh map exercise |        |
      | new-map | fresh  | question | Enter new map code | west   |
    And I open the SmoothLingua "peer" assignments page for "PEER"
    And I follow "Section: Review section"
    And I follow "Subsection: Review studio"
    And I follow "Lesson: Review lesson"
    Then the following should exist in the "smoothlingua-peer-inactive" table:
      | Pair       | Status                                                    |
      | Pair Birch | The previous target is missing from the published lesson. |
    And "#smoothlingua-peer-inactive button" "css_element" should not exist
    And "#smoothlingua-peer-inactive a[href*='view.php']" "css_element" should exist
    When I follow "Variants: Review routes"
    Then "Task: Map task" "link" should not exist
    When I follow "Task: Updated compass"
    Then the following should exist in the "smoothlingua-peer-rules" table:
      | Pair        | Effective rule        |
      | Alder Twins | Task: Updated compass |
      | Pair Alder  | Course: Peer workshop |
    When I follow "Variants: Review routes"
    And I follow "Task: Fresh map exercise"
    Then the following should exist in the "smoothlingua-peer-rules" table:
      | Pair       | Effective rule        |
      | Pair Alder | Course: Peer workshop |
    And I should not see "Pair Birch" in the "#smoothlingua-peer-rules" "css_element"
    And I should not see "Alder Twins" in the "#smoothlingua-peer-rules" "css_element"
