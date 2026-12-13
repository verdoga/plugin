@mod_smoothlingua @mod_smoothlingua_manualreview
Feature: Work access and keyboard navigation

  Background:
    Given the following "courses" exist:
      | shortname | fullname        |
      | C         | Review workshop |
    And the following "users" exist:
      | username | firstname | lastname |
      | a        | Ada       | Author   |
      | p        | Pat       | Peer     |
      | q        | Quinn     | Peer     |
      | u        | Uma       | Student  |
      | e        | Ellis     | Editor   |
      | t        | Terry     | Teacher  |
    And the following "course enrolments" exist:
      | user | course | role           |
      | a    | C      | student        |
      | p    | C      | student        |
      | q    | C      | student        |
      | u    | C      | student        |
      | e    | C      | editingteacher |
      | t    | C      | teacher        |
    And the following "groups" exist:
      | course | name   | idnumber |
      | C      | Pair P | pairp    |
    And the following "group members" exist:
      | group | user |
      | pairp | a    |
      | pairp | p    |

  Scenario: 09 Copied links and an open form lose access as soon as the assignment changes
    Given the following config values are set as admin:
      | enabled_stores | logstore_standard | tool_log          |
      | buffersize     | 0                 | logstore_standard |
    And the following SmoothLingua lesson "L" is published in "C":
      | id      | parent  | type     | title             |
      | private |         | task     | Private report    |
      | body    | private | question | Write your report |
    And I log in as "e"
    And I open SmoothLingua review settings for "C"
    And I save SmoothLingua review settings with peer "1" and teacher "1"
    And I open the SmoothLingua "peer" assignments page for "C"
    And I use "Add" for SmoothLingua peer group "Pair P"
    And "a" submits SmoothLingua task "private" in "L" as "private":
      | field | value   |
      | body  | BODY-09 |
    And I run all adhoc tasks
    And I log out
    And I log in as "p"
    And I open the SmoothLingua peer queue for "C"
    And the SmoothLingua queued reviews are "Private report"
    And I remember the SmoothLingua queue link for "Private report" as "p work"
    And I follow "Open review for Private report"
    And I remember the SmoothLingua reviewer history for "private" as "p history"
    And I visit the remembered SmoothLingua review address "p history"
    And I should see "BODY-09"
    When I log out
    And I log in as "u"
    And I open the SmoothLingua peer queue for "C"
    Then the SmoothLingua queued reviews are ""
    And the Moodle log records "0" safe SmoothLingua peer read denials for "u" in "L"
    And the SmoothLingua review address "p work" should deny access without exposing "BODY-09,Ada Author,Private report"
    And the Moodle log records "1" safe SmoothLingua peer read denials for "u" in "L"
    And the SmoothLingua review address "p history" should deny access without exposing "BODY-09,Ada Author,Private report"
    And the Moodle log records "2" safe SmoothLingua peer read denials for "u" in "L"
    When I log out
    And I log in as "a"
    Then the SmoothLingua review address "p work" should deny access without exposing "BODY-09,Private report"
    When I log out
    And I log in as "p"
    And I visit the remembered SmoothLingua review address "p work"
    And I retain the current SmoothLingua confirmation form
    And Moodle replaces "p" with "q" in group "Pair P" in course "C"
    And I submit the retained SmoothLingua confirmation with "REVOKED-09" and access is denied without exposing "BODY-09,Ada Author,Private report"
    Then the SmoothLingua review address "p work" should deny access without exposing "BODY-09,Ada Author,Private report"
    And the SmoothLingua review address "p history" should deny access without exposing "BODY-09,Ada Author,Private report"
    When I open the SmoothLingua peer queue for "C"
    Then the SmoothLingua queued reviews are ""
    When I run all adhoc tasks
    And I log out
    And I log in as "q"
    And I open the SmoothLingua peer queue for "C"
    Then the SmoothLingua queued reviews are "Private report"
    When I follow "Open review for Private report"
    And I open the SmoothLingua saved submission if linked
    Then I should see "BODY-09"
    When I log out
    And I log in as "a"
    And I open the accepted SmoothLingua history for "private"
    Then I should not see "REVOKED-09"
    And SmoothLingua review stage "Peer review" shows "Pending"
    When I log out
    And I log in as "t"
    And I open the SmoothLingua teacher queue for "C"
    Then the SmoothLingua queued reviews are ""

  @javascript
  Scenario: 11 Keyboard confirmation focuses the next filtered work and finally the empty message
    Given the following SmoothLingua lesson "L" is published in "C":
      | id    | parent | type     | title         |
      | first |        | task     | First         |
      | one   | first  | question | First answer  |
      | next  |        | task     | Next          |
      | two   | next   | question | Second answer |
    And the following SmoothLingua lesson "M" is published in "C":
      | id    | parent | type     | title        |
      | other |        | task     | Other        |
      | body  | other  | question | Other answer |
    And I log in as "e"
    And I open SmoothLingua review settings for "C"
    And I save SmoothLingua review settings with peer "1" and teacher "0"
    And I open the SmoothLingua "peer" assignments page for "C"
    And I use "Add" for SmoothLingua peer group "Pair P"
    And "a" submits SmoothLingua task "first" in "L" as "first":
      | field | value    |
      | one   | FIRST-11 |
    And I run all adhoc tasks
    And "a" submits SmoothLingua task "other" in "M" as "other":
      | field | value    |
      | body  | OTHER-11 |
    And I run all adhoc tasks
    And "a" submits SmoothLingua task "next" in "L" as "next":
      | field | value   |
      | two   | NEXT-11 |
    And I run all adhoc tasks
    And I log out
    And I log in as "p"
    And I open the SmoothLingua peer queue for "C"
    And the SmoothLingua queued reviews are "First,Other,Next"
    When I filter the SmoothLingua review queue by "L"
    Then the SmoothLingua queued reviews are "First,Next"
    When I tab to SmoothLingua control "Open review for First"
    And I press the enter key
    And I tab to SmoothLingua control "Comment (optional)"
    And I tab to SmoothLingua control "Confirm review"
    And I press the enter key
    Then the SmoothLingua review queue announces "Review confirmed."
    And the SmoothLingua queued reviews are "Next"
    And the focused element is "a[id^='smoothlingua-review-position-'][href*='returncmid=']" "css_element"
    When I press the enter key
    And I tab to SmoothLingua control "Comment (optional)"
    And I tab to SmoothLingua control "Confirm review"
    And I press the enter key
    Then the SmoothLingua review queue announces "Review confirmed."
    And the SmoothLingua queued reviews are ""
    And the focused element is "#smoothlingua-review-empty[tabindex='-1']" "css_element"
    When I clear the SmoothLingua review queue filter
    Then the SmoothLingua queued reviews are "Other"
