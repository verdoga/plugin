@mod_smoothlingua @mod_smoothlingua_manualreview @mod_smoothlingua_reviewnotices
Feature: Moodle delivers completed SmoothLingua review stages to the authors

  Background:
    Given the following "courses" exist:
      | shortname | fullname        |
      | C         | Review workshop |
      | D         | Another course  |
    And the following "users" exist:
      | username | firstname | lastname | email                |
      | a        | Ada       | Author   | ada@example.test     |
      | b        | Blair     | Author   | blair@example.test   |
      | j        | Jay       | Author   | jay@example.test     |
      | p        | Pat       | Peer     | pat@example.test     |
      | q        | Quinn     | Peer     | quinn@example.test   |
      | t        | Terry     | Teacher  | terry@example.test   |
      | e        | Ellis     | Editor   | ellis@example.test   |
      | u        | Uma       | Student  | uma@example.test     |
    And the following "course enrolments" exist:
      | user | course | role           |
      | a    | C      | student        |
      | b    | C      | student        |
      | j    | C      | student        |
      | p    | C      | student        |
      | q    | C      | student        |
      | u    | C      | student        |
      | t    | C      | teacher        |
      | e    | C      | editingteacher |
      | a    | D      | student        |
    And the following "groups" exist:
      | course | name      | idnumber |
      | C      | Pair P    | pairp    |
      | C      | Pair Q    | pairq    |
      | C      | Twin P    | twinp    |
      | C      | Pair      | pair     |
      | C      | Trio      | trio     |
      | C      | Pair B    | pairb    |
      | C      | Pair J    | pairj    |
    And the following "group members" exist:
      | group | user |
      | pairp | a    |
      | pairp | p    |
      | pairq | a    |
      | pairq | q    |
      | twinp | a    |
      | twinp | p    |
      | pairb | b    |
      | pairb | p    |
      | pairj | j    |
      | pairj | p    |
      | pair  | a    |
      | pair  | b    |
      | trio  | a    |
      | trio  | b    |
      | trio  | j    |

  @sl_r01 @javascript @behat_email
  Scenario Outline: R01 A final peer confirmation and a separate teacher confirmation reach the author
    Given an email catcher server is configured
    And the following config values are set as admin:
      | moodle_newlogin_disable | 1 | message |
    And I log in as "admin"
    And I navigate to "Messaging > Notification settings" in site administration
    And I set the field "email" to "1"
    And I press "Save changes"
    And the field "email" matches value "1"
    And I log out
    And I empty the email inbox
    And SmoothLingua recipient "a" uses language "<language>"
    And the following SmoothLingua lesson "Review notebook" is published in "C":
      | id     | parent | type     | title             |
      | report |        | task     | Field report      |
      | body   | report | question | Write your report |
    And I log in as "e"
    And I open SmoothLingua review settings for "C"
    And I save SmoothLingua review settings with peer "1" and teacher "1"
    And I open the SmoothLingua "peer" assignments page for "C"
    And I use "Add" for SmoothLingua peer group "Pair P"
    And I use "Add" for SmoothLingua peer group "<secondgroup>"
    And "a" submits SmoothLingua task "report" in "Review notebook" as "report":
      | field | value                  |
      | body  | PRIVATE-REPORT-CONTENT |
    And I run all adhoc tasks
    And I run the scheduled task "\mod_smoothlingua\task\dispatch_review_notices"
    Then accepted SmoothLingua work "report" has review flags "0,0"
    And Moodle has SmoothLingua review notifications only for:
      | user | provider            | count |
      | a    | peerreviewcompleted | 0     |
    And user "a" should have "0" emails
    When I log out
    And I log in as "p"
    And I open the SmoothLingua peer queue for "C"
    And I remember the SmoothLingua queue link for "Field report" as "peer position"
    And I save the author result for SmoothLingua review "peer position" as "author result"
    And I follow "Open review for Field report"
    And I set the field "Comment (optional)" to "PRIVATE-PEER-COMMENT"
    And I press "Confirm review"
    Then I should see "Review confirmed."
    And accepted SmoothLingua work "report" has review flags "<firstcount>,0"
    And Moodle has SmoothLingua review notifications only for:
      | user | provider            | count |
      | a    | peerreviewcompleted | 0     |
    When I run the scheduled task "\mod_smoothlingua\task\dispatch_review_notices"
    Then Moodle has SmoothLingua review notifications only for:
      | user | provider            | count        |
      | a    | peerreviewcompleted | <firstcount> |
    And user "a" should have "<firstcount>" emails
    When I confirm the remaining SmoothLingua peer position for "Field report" in "C" as "<lastpeer>"
    Then accepted SmoothLingua work "report" has review flags "1,0"
    When I run the scheduled task "\mod_smoothlingua\task\dispatch_review_notices"
    And I run the scheduled task "\mod_smoothlingua\task\dispatch_review_notices"
    Then Moodle has SmoothLingua review notifications only for:
      | user | provider            | count |
      | a    | peerreviewcompleted | 1     |
    And user "a" should have "1" emails
    And the SmoothLingua email to "a" with subject "<peer>" links result "author result" labelled "<linklabel>":
      | fragment               | visible |
      | Review workshop        | yes     |
      | Review notebook        | yes     |
      | Field report           | yes     |
      | PRIVATE-REPORT-CONTENT | no      |
      | PRIVATE-PEER-COMMENT   | no      |
      | sesskey=               | no      |
    When I log out
    And I log in as "a"
    And I open the notification popover
    And I follow the SmoothLingua popup notification "<peer>" for result "author result"
    Then SmoothLingua review stage "<peerlabel>" shows "<reviewed>"
    And SmoothLingua review stage "<teacherlabel>" shows "<pending>"
    When I open the author history from SmoothLingua result "author result"
    Then I should see "PRIVATE-REPORT-CONTENT"
    When I log out
    And I log in as "t"
    And I open the SmoothLingua teacher queue for "C"
    And I follow "Open review for Field report"
    And I set the field "Comment (optional)" to "PRIVATE-TEACHER-COMMENT"
    And I press "Confirm review"
    Then I should see "Review confirmed."
    And accepted SmoothLingua work "report" has review flags "1,1"
    And Moodle has SmoothLingua review notifications only for:
      | user | provider            | count |
      | a    | peerreviewcompleted | 1     |
    When I run the scheduled task "\mod_smoothlingua\task\dispatch_review_notices"
    And I run the scheduled task "\mod_smoothlingua\task\dispatch_review_notices"
    Then Moodle has SmoothLingua review notifications only for:
      | user | provider               | count |
      | a    | peerreviewcompleted    | 1     |
      | a    | teacherreviewcompleted | 1     |
    And user "a" should have "2" emails
    And user "p" should have "0" emails
    And user "q" should have "0" emails
    And user "t" should have "0" emails
    And user "u" should have "0" emails
    And user "admin" should have "0" emails
    And the SmoothLingua email to "a" with subject "<teacher>" links result "author result" labelled "<linklabel>":
      | fragment                | visible |
      | Review workshop         | yes     |
      | Review notebook         | yes     |
      | Field report            | yes     |
      | PRIVATE-REPORT-CONTENT  | no      |
      | PRIVATE-TEACHER-COMMENT | no      |
      | sesskey=                | no      |
    When I log out
    And I log in as "a"
    And I open the notification popover
    And I follow the SmoothLingua popup notification "<teacher>" for result "author result"
    Then SmoothLingua review stage "<peerlabel>" shows "<reviewed>"
    And SmoothLingua review stage "<teacherlabel>" shows "<reviewed>"

    Examples:
      | language | secondgroup | lastpeer | firstcount | peer                          | teacher                              | linklabel         | peerlabel      | teacherlabel              | pending          | reviewed  |
      | en       | Twin P      | none     | 1          | Peer review completed         | Teacher review completed             | View result       | Peer review    | Teacher review            | Pending          | Reviewed  |
      | en       | Pair Q      | q        | 0          | Peer review completed         | Teacher review completed             | View result       | Peer review    | Teacher review            | Pending          | Reviewed  |
      | ru       | Twin P      | none     | 1          | Задание прошло взаимопроверку | Задание проверено преподавателем     | Открыть результат | Взаимопроверка | Проверка преподавателем   | Ожидает проверки | Проверено |
      | ru       | Pair Q      | q        | 0          | Задание прошло взаимопроверку | Задание проверено преподавателем     | Открыть результат | Взаимопроверка | Проверка преподавателем   | Ожидает проверки | Проверено |

  @sl_r02
  Scenario Outline: R02 A completed rotation notifies each author once per stage
    Given the following SmoothLingua lesson "Speaking workshop" is published in "C":
      | id   | parent | type     | title      | answer |
      | oral |        | speaking | Roundtable |        |
      | auto |        | task     | Automatic  |        |
      | key  | auto   | question | Check      | cedar  |
    And the SmoothLingua lesson "Speaking workshop" has group mode "Visible groups"
    And I log in as "e"
    And I install speaking composition "<group>" in "<mode>" mode for "Roundtable" in "C" with rotation
    And I open SmoothLingua review settings for "C"
    And I save SmoothLingua review settings with peer "1" and teacher "1"
    And I open the SmoothLingua "peer" assignments page for "C"
    And I use "Add" for SmoothLingua peer group "Pair P"
    And I use "Add" for SmoothLingua peer group "Pair B"
    And I use "Add" for SmoothLingua peer group "Pair J"
    And "u" submits SmoothLingua task "auto" in "Speaking workshop" as "automatic":
      | field | value |
      | key   | cedar |
    And I log out
    And I am on the "Speaking workshop" "smoothlingua activity" page logged in as "a"
    And I open the player speaking chat for "oral"
    And I remember the speaking address as "rotation"
    And I log out
    When SmoothLingua authors "<authors>" submit pass "1" of "<lastpass>" in speaking chat "rotation"
    And the speaking learners "<authors>" confirm the shift in "rotation"
    And SmoothLingua authors "<authors>" submit pass "2" of "<lastpass>" in speaking chat "rotation"
    And I run all adhoc tasks
    And I run the scheduled task "\mod_smoothlingua\task\dispatch_review_notices"
    Then Moodle has SmoothLingua review notifications only for:
      | user | provider            | count |
      | a    | peerreviewcompleted | 0     |
    When I complete speaking pass "<lastpass>" of "rotation" as "<authors>"
    And I run all adhoc tasks
    And I log in as "p"
    And I open the SmoothLingua peer queue for "C"
    Then the SmoothLingua queued reviews are "Roundtable"
    When I remember the SmoothLingua queue link for "Roundtable" as "rotation peer"
    And I save the author result for SmoothLingua review "rotation peer" as "rotation result"
    And I follow "Open review for Roundtable"
    Then I should see "Full role cycle"
    When I press "Confirm review"
    Then I should see "Review confirmed."
    When I run the scheduled task "\mod_smoothlingua\task\dispatch_review_notices"
    Then Moodle sent SmoothLingua notifications for "<authors>" with "1,0" per author for result "rotation result"
    When I log out
    And I log in as "t"
    And I open the SmoothLingua teacher queue for "C"
    Then the SmoothLingua queued reviews are "Roundtable"
    When I follow "Open review for Roundtable"
    And I press "Confirm review"
    Then I should see "Review confirmed."
    When I run the scheduled task "\mod_smoothlingua\task\dispatch_review_notices"
    And I run the scheduled task "\mod_smoothlingua\task\dispatch_review_notices"
    Then Moodle sent SmoothLingua notifications for "<authors>" with "1,1" per author for result "rotation result"
    And accepted SmoothLingua work "automatic" has review flags "0,0"
    When I log out
    And I log in as "a"
    And I visit the remembered SmoothLingua review address "rotation result"
    Then SmoothLingua review stage "Peer review" shows "Reviewed"
    And SmoothLingua review stage "Teacher review" shows "Reviewed"
    When I log out
    And I log in as "b"
    And I visit the remembered SmoothLingua review address "rotation result"
    Then SmoothLingua review stage "Peer review" shows "Reviewed"
    And SmoothLingua review stage "Teacher review" shows "Reviewed"
    When I log out
    And I log in as "u"
    Then the SmoothLingua review address "rotation result" should deny access without exposing "a proof in pass 1"
    When I log out
    And I log in as "a"
    And I visit the remembered speaking address "rotation"
    And I press speaking "Redo"
    And I send the speaking text "ONLY-A-RESUBMITTED"
    And I press speaking "Done"
    Then the speaking status should show "Speaking work submitted."
    When I run all adhoc tasks
    And I run the scheduled task "\mod_smoothlingua\task\dispatch_review_notices"
    Then Moodle sent SmoothLingua notifications for "<authors>" with "1,1" per author for result "rotation result"
    When I log out
    And I log in as "p"
    And I open the SmoothLingua peer queue for "C"
    And I remember the SmoothLingua queue link for "Roundtable" as "repeat peer"
    And SmoothLingua links "rotation peer" and "repeat peer" identify different work and different positions
    And I save the author result for SmoothLingua review "repeat peer" as "rotation repeat"
    And I follow "Open review for Roundtable"
    And I press "Confirm review"
    Then I should see "Review confirmed."
    When I log out
    And I log in as "t"
    And I open the SmoothLingua teacher queue for "C"
    And I follow "Open review for Roundtable"
    And I press "Confirm review"
    Then I should see "Review confirmed."
    When I run the scheduled task "\mod_smoothlingua\task\dispatch_review_notices"
    And I run the scheduled task "\mod_smoothlingua\task\dispatch_review_notices"
    Then Moodle sent SmoothLingua notifications for "<authors>" with "1,1" per author for result "rotation result" plus two to "a" for result "rotation repeat"

    Examples:
      | mode  | group | authors | lastpass |
      | Pair  | Pair  | a,b     | 2        |
      | Group | Trio  | a,b,j   | 3        |

  @sl_r03 @javascript
  Scenario: R03 Native confirmation replay and reconciliation do not resend either stage
    Given the following SmoothLingua lesson "Review notebook" is published in "C":
      | id       | parent   | type     | title        |
      | solo     |          | task     | Solo report  |
      | solotext | solo     | question | Solo prompt  |
      | paired   |          | task     | Peer report  |
      | pairtext | paired   | question | Peer prompt  |
    And I log in as "e"
    And I open SmoothLingua review settings for "C"
    And I save SmoothLingua review settings with peer "1" and teacher "1"
    And "a" submits SmoothLingua task "solo" in "Review notebook" as "solo":
      | field    | value          |
      | solotext | TEACHER-ONLY   |
    And I run all adhoc tasks
    And I log out
    And I log in as "t"
    And I open the SmoothLingua teacher queue for "C"
    Then the SmoothLingua queued reviews are "Solo report"
    When I follow "Open review for Solo report"
    And I open a tab named "teacher_replay" on the current page
    And "Confirm review" "button" should exist
    And I open a tab named "teacher_first" on the current page
    And I press "Confirm review"
    Then I should see "Review confirmed."
    When I switch to "teacher_replay" window
    And I press "Confirm review"
    Then I should see "Your review was already confirmed."
    And accepted SmoothLingua work "solo" has review flags "0,1"
    When I run the scheduled task "\mod_smoothlingua\task\sweep_reviews"
    And I run all adhoc tasks
    And I run the scheduled task "\mod_smoothlingua\task\dispatch_review_notices"
    And I run the scheduled task "\mod_smoothlingua\task\dispatch_review_notices"
    Then Moodle has SmoothLingua review notifications only for:
      | user | provider               | count |
      | a    | teacherreviewcompleted | 1     |
    When I log out
    And I log in as "e"
    And I open the SmoothLingua "peer" assignments page for "C"
    And I use "Add" for SmoothLingua peer group "Pair P"
    And "a" submits SmoothLingua task "paired" in "Review notebook" as "paired":
      | field    | value       |
      | pairtext | PEER-REPLAY |
    And I run all adhoc tasks
    And I log out
    And I log in as "p"
    And I open the SmoothLingua peer queue for "C"
    And I follow "Open review for Peer report"
    And I open a tab named "peer_replay" on the current page
    And "Confirm review" "button" should exist
    And I open a tab named "peer_first" on the current page
    And I press "Confirm review"
    Then I should see "Review confirmed."
    When I switch to "peer_replay" window
    And I press "Confirm review"
    Then I should see "Your review was already confirmed."
    And accepted SmoothLingua work "paired" has review flags "1,0"
    When I run the scheduled task "\mod_smoothlingua\task\sweep_reviews"
    And I run all adhoc tasks
    And I run the scheduled task "\mod_smoothlingua\task\dispatch_review_notices"
    And I run the scheduled task "\mod_smoothlingua\task\dispatch_review_notices"
    Then Moodle has SmoothLingua review notifications only for:
      | user | provider               | count |
      | a    | peerreviewcompleted    | 1     |
      | a    | teacherreviewcompleted | 1     |

  @sl_r04
  Scenario Outline: R04 A result requires active access and the exact author and activity
    Given the following SmoothLingua lesson "Review notebook" is published in "C":
      | id     | parent | type     | title         |
      | report |        | task     | Field report  |
      | body   | report | question | Report prompt |
      | other  |        | task     | Other report  |
      | extra  | other  | question | Other prompt  |
    And the following SmoothLingua lesson "Other module" is published in "C":
      | id     | parent | type     | title         |
      | report |        | task     | Field report  |
      | body   | report | question | Report prompt |
    And the following SmoothLingua lesson "Other course notebook" is published in "D":
      | id     | parent | type     | title         |
      | report |        | task     | Field report  |
      | body   | report | question | Report prompt |
    And I log in as "e"
    And I open SmoothLingua review settings for "C"
    And I save SmoothLingua review settings with peer "1" and teacher "0"
    And I open the SmoothLingua "peer" assignments page for "C"
    And I use "Add" for SmoothLingua peer group "Pair P"
    And I use "Add" for SmoothLingua peer group "Pair B"
    And "a" submits SmoothLingua task "report" in "Review notebook" as "author work":
      | field | value               |
      | body  | PRIVATE-AUTHOR-WORK |
    And "b" submits SmoothLingua task "other" in "Review notebook" as "other work":
      | field | value              |
      | extra | PRIVATE-OTHER-WORK |
    And I run all adhoc tasks
    And I log out
    And I log in as "p"
    And I open the SmoothLingua peer queue for "C"
    And I remember the SmoothLingua queue link for "Field report" as "original position"
    And I remember the SmoothLingua queue link for "Other report" as "foreign position"
    And I follow "Open review for Field report"
    And I press "Confirm review"
    Then accepted SmoothLingua work "author work" has review flags "1,0"
    When I save the author result for SmoothLingua review "original position" as "original result"
    And I <firstaccess> learners to view SmoothLingua lesson "Review notebook"
    And I run the scheduled task "\mod_smoothlingua\task\dispatch_review_notices"
    Then Moodle has SmoothLingua review notifications only for:
      | user | provider            | count   |
      | a    | peerreviewcompleted | <count> |
    When I prohibit learners to view SmoothLingua lesson "Review notebook"
    And I log out
    And I log in as "a"
    Then the SmoothLingua review address "original result" should deny access without exposing "PRIVATE-AUTHOR-WORK"
    When I allow learners to view SmoothLingua lesson "Review notebook"
    And I run the scheduled task "\mod_smoothlingua\task\dispatch_review_notices"
    Then Moodle has SmoothLingua review notifications only for:
      | user | provider            | count   |
      | a    | peerreviewcompleted | <count> |
    When I visit the remembered SmoothLingua review address "original result"
    Then SmoothLingua review stage "Peer review" shows "Reviewed"
    And SmoothLingua result "original result" with review "foreign position" denies access without exposing "PRIVATE-OTHER-WORK"
    And SmoothLingua result "original result" with module "Other module" denies access without exposing "PRIVATE-AUTHOR-WORK"
    And SmoothLingua result "original result" with module "Other course notebook" denies access without exposing "PRIVATE-AUTHOR-WORK"
    When I log out
    And I log in as "u"
    Then the SmoothLingua review address "original result" should deny access without exposing "PRIVATE-AUTHOR-WORK"
    When I log out
    And I log in as "guest"
    And I visit the remembered SmoothLingua review address "original result"
    Then I should not see "PRIVATE-AUTHOR-WORK"
    And ".smoothlingua-review-result" "css_element" should not exist

    Examples:
      | firstaccess | count |
      | prohibit   | 0     |
      | allow      | 1     |

  @sl_r05 @javascript @_file_upload
  Scenario Outline: R05 Moodle's own notification controls save the popup and email switches independently
    Given SmoothLingua recipient "a" uses language "<language>"
    And the following SmoothLingua lesson "Review notebook" is published in "C":
      | id     | parent | type     | title         |
      | report |        | task     | Field report  |
      | body   | report | question | Report prompt |
    And I log in as "admin"
    And I navigate to "Messaging > Notification settings" in site administration
    And I set the field "email" to "1"
    And I press "Save changes"
    And the field "email" matches value "1"
    And I visit "/message/notificationpreferences.php"
    Then I should see "Import notifications"
    And I should see "Peer review completed"
    And I should see "Teacher review completed"
    When I set the SmoothLingua "importnotification" notification switches to popup "0" and email "1"
    And I set the SmoothLingua "importnotification" notification switches to popup "1" and email "0"
    And I queue SmoothLingua fixture "trail.zip" as "review settings import" through the upload form
    And I run Moodle import tasks for "review settings import" until target choice
    And I run the scheduled task "\mod_smoothlingua\task\dispatch_import_notices"
    And I reload the page
    And I open the notification popover
    Then I should see "Import needs your decision" in the "#nav-notification-popover-container" "css_element"
    When I follow the SmoothLingua import popup "Import needs your decision" for "review settings import"
    When I log out
    And I log in as "a"
    And I visit "/message/notificationpreferences.php"
    Then I should see "<peer>"
    And I should see "<teacher>"
    And "#message_provider_mod_smoothlingua_importnotification_popup" "css_element" should not exist
    And "#message_provider_mod_smoothlingua_importnotification_email" "css_element" should not exist
    When I set the SmoothLingua "peerreviewcompleted" notification switches to popup "0" and email "1"
    And I set the SmoothLingua "peerreviewcompleted" notification switches to popup "1" and email "0"
    And I set the SmoothLingua "teacherreviewcompleted" notification switches to popup "0" and email "1"
    And I set the SmoothLingua "teacherreviewcompleted" notification switches to popup "1" and email "0"
    And I log out
    And I log in as "e"
    And I open SmoothLingua review settings for "C"
    And I save SmoothLingua review settings with peer "1" and teacher "1"
    And I open the SmoothLingua "peer" assignments page for "C"
    And I use "Add" for SmoothLingua peer group "Pair P"
    And "a" submits SmoothLingua task "report" in "Review notebook" as "settings work":
      | field | value                 |
      | body  | NOTIFICATION-SETTINGS |
    And I run all adhoc tasks
    And I log out
    And I log in as "p"
    And I open the SmoothLingua peer queue for "C"
    And I remember the SmoothLingua queue link for "Field report" as "settings peer"
    And I save the author result for SmoothLingua review "settings peer" as "settings result"
    And I follow "Open review for Field report"
    And I press "Confirm review"
    And I log out
    And I log in as "t"
    And I open the SmoothLingua teacher queue for "C"
    And I follow "Open review for Field report"
    And I press "Confirm review"
    And I run the scheduled task "\mod_smoothlingua\task\dispatch_review_notices"
    And I log out
    And I log in as "a"
    And I open the notification popover
    And I follow the SmoothLingua popup notification "<peer>" for result "settings result"
    And I open the notification popover
    And I follow the SmoothLingua popup notification "<teacher>" for result "settings result"
    When I open the author history from SmoothLingua result "settings result"
    Then I should see "NOTIFICATION-SETTINGS"

    Examples:
      | language | peer                          | teacher                          |
      | en       | Peer review completed         | Teacher review completed         |
      | ru       | Задание прошло взаимопроверку | Задание проверено преподавателем |
