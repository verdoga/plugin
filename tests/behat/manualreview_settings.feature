@mod_smoothlingua @mod_smoothlingua_manualreview
Feature: Course review modes and routes

  Background:
    Given the following "courses" exist:
      | shortname | fullname        |
      | C         | Review workshop |
    And the following "users" exist:
      | username | firstname | lastname |
      | a        | Ada       | Author   |
      | p        | Pat       | Peer     |
      | q        | Quinn     | Peer     |
      | t        | Terry     | Teacher  |
      | e        | Ellis     | Editor   |
    And the following "course enrolments" exist:
      | user | course | role    |
      | a    | C      | student |
      | p    | C      | student |
      | q    | C      | student |

  Scenario: 01 Course navigation and independent settings respect each role
    Given the following "course enrolments" exist:
      | user | course | role           |
      | t    | C      | teacher        |
      | e    | C      | editingteacher |
    And the following SmoothLingua lesson "L" is published in "C":
      | id   | parent | type | title   |
      | note |        | text | Welcome |
    When I am on the "C" "course" page logged in as "e"
    And I navigate to "Review settings" in current page administration
    Then the field "Enable peer review" matches value "0"
    And the field "Enable teacher review" matches value "0"
    When I save and reopen each SmoothLingua review setting:
      | peer | teacher |
      | 1    | 0       |
      | 1    | 1       |
      | 0    | 1       |
      | 0    | 0       |
    And I am on the "C" "course" page
    Then the SmoothLingua course navigation should include "reviewsettings.php,assignments.php,reviewqueue.php?stage=teacher"
    When I navigate to "SmoothLingua assignments" in current page administration
    And I click on "a[href*='/mod/smoothlingua/peerassignments.php']" "css_element" in the "#region-main" "css_element"
    Then I should see "Peer review" in the "#region-main h2" "css_element"
    And the SmoothLingua assignments page should retain Moodle course "C"
    When I log out
    And I am on the "C" "course" page logged in as "t"
    Then the SmoothLingua course navigation should include "reviewqueue.php?stage=teacher"
    And the SmoothLingua course navigation should omit "assignments.php,peerassignments.php,reviewsettings.php"
    And the SmoothLingua review settings for "C" should deny access
    And the SmoothLingua review overview should deny access
    When I log out
    And I am on the "C" "course" page logged in as "p"
    Then the SmoothLingua course navigation should include "reviewqueue.php?stage=peer"
    And the SmoothLingua course navigation should omit "assignments.php,peerassignments.php,reviewsettings.php,reviewqueue.php?stage=teacher"
    And the SmoothLingua review settings for "C" should deny access
    And the SmoothLingua teacher queue for "C" should deny access

  Scenario: 06 A missing pair blocks peer-only work until teacher fallback is enabled
    Given the following "courses" exist:
      | shortname | fullname       |
      | OTHER     | Other workshop |
    And the following "course enrolments" exist:
      | user | course | role           |
      | e    | C      | editingteacher |
      | e    | OTHER  | editingteacher |
      | a    | OTHER  | student        |
    And the following SmoothLingua lesson "L" is published in "C":
      | id     | parent | type     | title             |
      | letter |        | task     | Letter            |
      | body   | letter | question | Write your letter |
    And the following SmoothLingua lesson "Other lesson" is published in "OTHER":
      | id     | parent | type     | title             |
      | letter |        | task     | Other letter      |
      | body   | letter | question | Write your letter |
    And I log in as "e"
    And I open SmoothLingua review settings for "OTHER"
    And I save SmoothLingua review settings with peer "1" and teacher "0"
    And I open SmoothLingua review settings for "C"
    And I save SmoothLingua review settings with peer "1" and teacher "0"
    And "a" submits SmoothLingua task "letter" in "L" as "letter":
      | field | value     |
      | body  | SEALED-06 |
    And "a" submits SmoothLingua task "letter" in "Other lesson" as "other":
      | field | value    |
      | body  | OTHER-06 |
    And I run all adhoc tasks
    When I log out
    And I log in as "admin"
    And I open the SmoothLingua review overview filtered to "OTHER" and "blocked"
    Then I should see "Other letter" in the "#region-main" "css_element"
    When I open the SmoothLingua review overview filtered to "C" and "blocked"
    Then I should see "Letter" in the "#region-main" "css_element"
    And I should see "No peer reviewers are assigned for this work."
    And I should not see "Other letter"
    And I should not see "SEALED-06"
    And "a[href*='workhistory.php'], a[href*='review.php?'], form textarea" "css_element" should not exist in the "#region-main" "css_element"
    When I log out
    And I log in as "e"
    And I open SmoothLingua review settings for "C"
    And I save SmoothLingua review settings with peer "1" and teacher "1"
    And I run all adhoc tasks
    And I open the SmoothLingua teacher queue for "C"
    Then the SmoothLingua queued reviews are "Letter"
    When I follow "Open review for Letter"
    Then SmoothLingua review stage "Peer review" shows "Unavailable"
    And SmoothLingua review stage "Teacher review" shows "Pending"
    And I should see "No peer reviewers are assigned for this work."
    When I log out
    And I log in as "admin"
    And I open the SmoothLingua review overview filtered to "C" and "blocked"
    Then I should see "No review work matches these filters."

  Scenario: 07 A temporarily ineligible teacher leaves a visible reason
    Given the following "course enrolments" exist:
      | user | course | role    |
      | t    | C      | teacher |
    And the following "groups" exist:
      | course | name | idnumber |
      | C      | Red  | red      |
      | C      | Blue | blue     |
    And the following "group members" exist:
      | group | user |
      | red   | a    |
      | blue  | t    |
    And the following SmoothLingua lesson "L" is published in "C":
      | id     | parent | type     | title             |
      | report |        | task     | Red report        |
      | body   | report | question | Write your report |
    And the SmoothLingua lesson "L" has group mode "Separate groups"
    And SmoothLingua reviewers with role "teacher" cannot access all groups in "C"
    And I log in as "admin"
    And I open SmoothLingua review settings for "C"
    And I save SmoothLingua review settings with peer "0" and teacher "1"
    And "a" submits SmoothLingua task "report" in "L" as "report":
      | field | value     |
      | body  | SEALED-07 |
    And I run all adhoc tasks
    When I log out
    And I log in as "t"
    And I open the SmoothLingua teacher queue for "C"
    Then I should see "No work is available for review."
    When I log out
    And I log in as "admin"
    And I open the SmoothLingua review overview filtered to "C" and "blocked"
    Then I should see "Red report"
    And I should see "No eligible teacher is available for this work."
    And I should not see "SEALED-07"
    And "a[href*='workhistory.php'], a[href*='review.php?']" "css_element" should not exist in the "#region-main" "css_element"
    When I open SmoothLingua review settings for "C"
    Then the field "Enable teacher review" matches value "1"
    When the following "group members" exist:
      | group | user |
      | red   | t    |
    And I run all adhoc tasks
    And I log out
    And I log in as "t"
    And I open the SmoothLingua teacher queue for "C"
    Then the SmoothLingua queued reviews are "Red report"
    When I follow "Open review for Red report"
    And I open the SmoothLingua saved submission if linked
    Then I should see "SEALED-07"

  Scenario: 08 Turning both modes off closes work even across a quick re-enable
    Given the following "course enrolments" exist:
      | user | course | role           |
      | e    | C      | editingteacher |
    And the following "groups" exist:
      | course | name   | idnumber |
      | C      | Pair P | pairp    |
    And the following "group members" exist:
      | group | user |
      | pairp | a    |
      | pairp | p    |
    And the following SmoothLingua lesson "L" is published in "C":
      | id         | parent   | type     | title          |
      | oldpeer    |          | task     | Old peer       |
      | peertext   | oldpeer  | question | First answer   |
      | oldteach   |          | task     | Old teacher    |
      | teachtext  | oldteach | question | Second answer  |
      | off        |          | task     | While disabled |
      | offtext    | off      | question | Third answer   |
      | fresh      |          | task     | Fresh          |
      | freshtext  | fresh    | question | Fourth answer  |
    And I log in as "e"
    And I open SmoothLingua review settings for "C"
    And I save SmoothLingua review settings with peer "1" and teacher "1"
    And I open the SmoothLingua "peer" assignments page for "C"
    And I use "Add" for SmoothLingua peer group "Pair P"
    And "a" submits SmoothLingua task "oldpeer" in "L" as "oldpeer":
      | field    | value   |
      | peertext | PEER-08 |
    And "a" submits SmoothLingua task "oldteach" in "L" as "oldteacher":
      | field     | value    |
      | teachtext | TEACH-08 |
    And I run all adhoc tasks
    And I log out
    And I log in as "p"
    And I open the SmoothLingua peer queue for "C"
    And I remember the SmoothLingua queue link for "Old peer" as "old peer link"
    And I follow "Open review for Old teacher"
    And I set the field "Comment (optional)" to "KEPT-08"
    And I press "Confirm review"
    And I log out
    And I log in as "e"
    And I open the SmoothLingua teacher queue for "C"
    And I remember the SmoothLingua queue link for "Old teacher" as "old teacher link"
    When I open SmoothLingua review settings for "C"
    And I save SmoothLingua review settings with peer "0" and teacher "0"
    And "a" submits SmoothLingua task "off" in "L" as "while disabled":
      | field   | value  |
      | offtext | OFF-08 |
    And I open the SmoothLingua teacher queue for "C"
    Then the SmoothLingua queued reviews are ""
    And the SmoothLingua review address "old teacher link" should deny access without exposing "TEACH-08"
    When I log out
    And I log in as "p"
    And I open the SmoothLingua peer queue for "C"
    Then the SmoothLingua queued reviews are ""
    And the SmoothLingua review address "old peer link" should deny access without exposing "PEER-08"
    When I log out
    And I log in as "e"
    And I open SmoothLingua review settings for "C"
    And I save SmoothLingua review settings with peer "1" and teacher "1"
    And I run all adhoc tasks
    And I open the SmoothLingua teacher queue for "C"
    Then the SmoothLingua queued reviews are ""
    When I log out
    And I log in as "p"
    And I open the SmoothLingua peer queue for "C"
    Then the SmoothLingua queued reviews are ""
    When I log out
    And I log in as "a"
    And I open the accepted SmoothLingua history for "while disabled"
    Then I should see "OFF-08"
    And I should not see "Review result" in the "#region-main" "css_element"
    When I open the accepted SmoothLingua history for "oldteacher"
    Then I should see "Closed" in the "#region-main" "css_element"
    And the SmoothLingua review receipts are:
      | reviewer | role          | comment |
      | Pat Peer | Peer reviewer | KEPT-08 |
    When "a" submits SmoothLingua task "fresh" in "L" as "fresh":
      | field     | value    |
      | freshtext | FRESH-08 |
    And I run all adhoc tasks
    And I log out
    And I log in as "p"
    And I open the SmoothLingua peer queue for "C"
    Then the SmoothLingua queued reviews are "Fresh"
    When I log out
    And I log in as "e"
    And I open the SmoothLingua teacher queue for "C"
    Then the SmoothLingua queued reviews are ""

  Scenario: 14 Disabling one mode retains prior decisions and only reroutes unfinished work
    Given the following "course enrolments" exist:
      | user | course | role           |
      | e    | C      | editingteacher |
    And the following "groups" exist:
      | course | name   | idnumber |
      | C      | Pair P | pairp    |
      | C      | Pair Q | pairq    |
    And the following "group members" exist:
      | group | user |
      | pairp | a    |
      | pairp | p    |
      | pairq | a    |
      | pairq | q    |
    And the following SmoothLingua lesson "L" is published in "C":
      | id      | parent  | type     | title          |
      | partial |         | task     | Partial        |
      | part    | partial | question | Partial answer |
      | ready   |         | task     | Ready          |
      | done    | ready   | question | Ready answer   |
    And I log in as "e"
    And I open SmoothLingua review settings for "C"
    And I save SmoothLingua review settings with peer "1" and teacher "1"
    And I open the SmoothLingua "peer" assignments page for "C"
    And I use "Add" for SmoothLingua peer group "Pair P"
    And I follow "Section: General"
    And I follow "Lesson: L"
    And I follow "Task: Partial"
    And I use "Add" for SmoothLingua peer group "Pair Q"
    And "a" submits SmoothLingua task "partial" in "L" as "partial":
      | field | value   |
      | part  | PART-14 |
    And "a" submits SmoothLingua task "ready" in "L" as "ready":
      | field | value    |
      | done  | READY-14 |
    And I run all adhoc tasks
    And I log out
    And I log in as "p"
    And I open the SmoothLingua peer queue for "C"
    And I follow "Open review for Partial"
    And I set the field "Comment (optional)" to "KEEP-14"
    And I press "Confirm review"
    And I follow "Open review for Ready"
    And I press "Confirm review"
    And I log out
    And I log in as "e"
    And I open the SmoothLingua teacher queue for "C"
    And the SmoothLingua queued reviews are "Ready"
    When I open SmoothLingua review settings for "C"
    And I save SmoothLingua review settings with peer "1" and teacher "0"
    And I run all adhoc tasks
    And I open the SmoothLingua teacher queue for "C"
    Then the SmoothLingua queued reviews are ""
    When I log out
    And I log in as "q"
    And I open the SmoothLingua peer queue for "C"
    Then the SmoothLingua queued reviews are "Partial"
    When I log out
    And I log in as "a"
    And I open the accepted SmoothLingua history for "ready"
    Then SmoothLingua review stage "Peer review" shows "Reviewed"
    When I log out
    And I log in as "e"
    And I open SmoothLingua review settings for "C"
    And I save SmoothLingua review settings with peer "0" and teacher "1"
    And I run all adhoc tasks
    And I open the SmoothLingua teacher queue for "C"
    Then the SmoothLingua queued reviews are "Partial"
    When I follow "Open review for Partial"
    Then SmoothLingua review stage "Peer review" shows "Cancelled"
    And the SmoothLingua review receipts are:
      | reviewer | role          | comment |
      | Pat Peer | Peer reviewer | KEEP-14 |
    When I log out
    And I log in as "q"
    And I open the SmoothLingua peer queue for "C"
    Then the SmoothLingua queued reviews are ""
    When I log out
    And I log in as "a"
    And I open the accepted SmoothLingua history for "ready"
    Then SmoothLingua review stage "Peer review" shows "Reviewed"
