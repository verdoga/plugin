@mod_smoothlingua @mod_smoothlingua_manualreview
Feature: Review of saved text conversations

  Background:
    Given the following "courses" exist:
      | shortname | fullname        |
      | C         | Review workshop |
    And the following "users" exist:
      | username | firstname | lastname |
      | a        | Ada       | Author   |
      | b        | Blair     | Author   |
      | p        | Pat       | Peer     |
      | q        | Quinn     | Peer     |
      | u        | Uma       | Student  |
      | e        | Ellis     | Editor   |
    And the following "course enrolments" exist:
      | user | course | role           |
      | a    | C      | student        |
      | b    | C      | student        |
      | p    | C      | student        |
      | q    | C      | student        |
      | u    | C      | student        |
      | e    | C      | editingteacher |
    And the following "groups" exist:
      | course | name     | idnumber |
      | C      | Authors  | ab       |
      | C      | Pair AP  | ap       |
      | C      | Pair BQ  | bq       |
      | C      | Pair BP  | bp       |
    And the following "group members" exist:
      | group | user |
      | ab    | a    |
      | ab    | b    |
      | ap    | a    |
      | ap    | p    |
      | bq    | b    |
      | bq    | q    |
      | bp    | b    |
      | bp    | p    |
    And the following SmoothLingua lesson "L" is published in "C":
      | id   | parent | type     | title     |
      | talk |        | speaking | Interview |
    And the SmoothLingua lesson "L" has group mode "Visible groups"
    And I log in as "e"
    And I open SmoothLingua review settings for "C"
    And I save SmoothLingua review settings with peer "1" and teacher "0"

  @javascript
  Scenario: 12 A single-pass joint chat routes personal Done and protects the saved text boundary
    Given I install speaking composition "Authors" in "Pair" mode for "Interview" in "C" without rotation
    And I open the SmoothLingua "peer" assignments page for "C"
    And I use "Add" for SmoothLingua peer group "Pair AP"
    And I use "Add" for SmoothLingua peer group "Pair BQ"
    And I open the speaking list in course "C"
    And I press "Enable common results"
    And I log out
    And I am on the "L" "smoothlingua activity" page logged in as "a"
    And I open the player speaking chat for "talk"
    When I send the speaking text "BOUNDARY-A-12"
    And I press speaking "Done"
    And I remember the speaking address as "interview"
    And I start a separate speaking session "partner" as "b" for "Blair Author"
    And I visit the remembered speaking address "interview"
    And I send the speaking text "AFTER-A-12"
    And I run all adhoc tasks
    And I log out
    And I log in as "p"
    And I open the SmoothLingua peer queue for "C"
    Then the SmoothLingua queued reviews are "Interview"
    And I should see "Individual submission"
    And I remember the SmoothLingua queue link for "Interview" as "a interview"
    When I follow "Open review for Interview"
    And I open the SmoothLingua saved submission if linked
    Then I should see "BOUNDARY-A-12"
    And I should not see "AFTER-A-12"
    And "Send" "button" should not exist in the "#region-main" "css_element"
    And "Done" "button" should not exist in the "#region-main" "css_element"
    And "Redo" "button" should not exist in the "#region-main" "css_element"
    When I log out
    And I log in as "q"
    And I open the SmoothLingua peer queue for "C"
    Then the SmoothLingua queued reviews are ""
    When I log out
    And I log in as "b"
    And I visit the remembered speaking address "interview"
    And I press speaking "Done"
    And I run all adhoc tasks
    And I log out
    And I log in as "q"
    And I open the SmoothLingua peer queue for "C"
    Then the SmoothLingua queued reviews are "Interview"
    And I remember the SmoothLingua queue link for "Interview" as "b interview"
    And SmoothLingua links "a interview" and "b interview" identify different work and different positions
    When I follow "Open review for Interview"
    And I open the SmoothLingua saved submission if linked
    Then I should see "AFTER-A-12"
    When I log out
    And I log in as "p"
    And I visit the remembered SmoothLingua review address "a interview"
    And I set the field "Comment (optional)" to "PRIVATE-P-12"
    And I press "Confirm review"
    And I switch to speaking session "original" for "Ada Author"
    And I notice the next speaking refresh
    Then the speaking browser should complete another refresh
    And SmoothLingua review stage "Peer review" shows "Reviewed"
    And the SmoothLingua review receipts are:
      | reviewer | role          | comment      |
      | Pat Peer | Peer reviewer | PRIVATE-P-12 |
    When I reload the page
    Then SmoothLingua review stage "Peer review" shows "Reviewed"
    And the SmoothLingua review receipts are:
      | reviewer | role          | comment      |
      | Pat Peer | Peer reviewer | PRIVATE-P-12 |
    When I open the speaking list in course "C"
    And I select the speaking list tab "Chat history"
    Then the speaking row for "Interview" in "Authors" should show "Peer review · Reviewed"
    When I switch to speaking session "partner" for "Pat Peer"
    And I log out
    And I log in as "b"
    And I visit the remembered speaking address "interview"
    Then SmoothLingua review stage "Peer review" shows "Pending"
    And I should not see "PRIVATE-P-12"
    When I log out
    And I log in as "u"
    And I open the speaking list in course "C"
    And I select the speaking list tab "Common results"
    And I open the speaking list chat for "Interview" in "Authors"
    Then the speaking history should contain "BOUNDARY-A-12" once
    And the speaking history should contain "AFTER-A-12" once
    And I should not see "PRIVATE-P-12"
    And I should not see "Review result" in the "#region-main" "css_element"

  Scenario: 13 Swap roles queues one complete work with both passes and excludes every author
    Given I install speaking composition "Authors" in "Pair" mode for "Interview" in "C" with rotation
    And I open the SmoothLingua "peer" assignments page for "C"
    And I use "Add" for SmoothLingua peer group "Authors"
    And I use "Add" for SmoothLingua peer group "Pair AP"
    And I use "Add" for SmoothLingua peer group "Pair BP"
    And I log out
    And I am on the "L" "smoothlingua activity" page logged in as "a"
    And I open the player speaking chat for "talk"
    And I send the speaking text "A1-13"
    And I press speaking "Done"
    And I remember the speaking address as "cycle"
    And I log out
    And I log in as "b"
    And I visit the remembered speaking address "cycle"
    And I send the speaking text "B1-13"
    And I press speaking "Done"
    And I press speaking "Swap roles"
    And I log out
    And I log in as "a"
    And I visit the remembered speaking address "cycle"
    And I press speaking "Swap roles"
    And the speaking chat should show "Pass 2 of 2" as its "pass"
    And I send the speaking text "A2-13"
    And I press speaking "Done"
    When I run all adhoc tasks
    And I visit the remembered speaking address "cycle"
    Then I should see "Waiting for submissions" in the "#region-main" "css_element"
    When I log out
    And I log in as "p"
    And I open the SmoothLingua peer queue for "C"
    Then the SmoothLingua queued reviews are ""
    When I log out
    And I log in as "b"
    And I visit the remembered speaking address "cycle"
    And I send the speaking text "B2-13"
    And I press speaking "Done"
    And I run all adhoc tasks
    And I log out
    And I log in as "p"
    And I open the SmoothLingua peer queue for "C"
    Then the SmoothLingua queued reviews are "Interview"
    And I should see "Full role cycle"
    And I remember the SmoothLingua queue link for "Interview" as "full cycle"
    When I follow "Open review for Interview"
    Then the SmoothLingua reviewer histories have these saved boundaries:
      | author       | pass | present | absent      |
      | Ada Author   | 1    | A1-13   | B1-13,A2-13 |
      | Blair Author | 1    | B1-13   | A2-13,B2-13 |
      | Ada Author   | 2    | A2-13   | B2-13       |
      | Blair Author | 2    | B2-13   |             |
    When I log out
    And I log in as "a"
    And I open the SmoothLingua peer queue for "C"
    Then the SmoothLingua queued reviews are ""
    And the SmoothLingua review address "full cycle" should deny access without exposing "B1-13,B2-13"
    When I log out
    And I log in as "b"
    And I open the SmoothLingua peer queue for "C"
    Then the SmoothLingua queued reviews are ""
    And the SmoothLingua review address "full cycle" should deny access without exposing "A1-13,A2-13"
    When I log out
    And I log in as "p"
    And I visit the remembered SmoothLingua review address "full cycle"
    And I set the field "Comment (optional)" to "CYCLE-13"
    And I press "Confirm review"
    Then I should see "Review confirmed."
    And the SmoothLingua queued reviews are ""
    When I log out
    And I log in as "a"
    And I visit the remembered speaking address "cycle"
    Then SmoothLingua review stage "Peer review" shows "Reviewed"
    And the SmoothLingua review receipts are:
      | reviewer | role          | comment  |
      | Pat Peer | Peer reviewer | CYCLE-13 |
    And "Confirm review" "button" should not exist
    When I log out
    And I log in as "b"
    And I visit the remembered speaking address "cycle"
    Then SmoothLingua review stage "Peer review" shows "Reviewed"
    And the SmoothLingua review receipts are:
      | reviewer | role          | comment  |
      | Pat Peer | Peer reviewer | CYCLE-13 |
    And "Confirm review" "button" should not exist
