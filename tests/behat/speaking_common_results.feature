@mod @mod_smoothlingua @mod_smoothlingua_speaking
Feature: Reading published and historical SmoothLingua conversations

  Background:
    Given the following "courses" exist:
      | shortname | fullname        |
      | SPEECH    | Speaking course |
    And the following "users" exist:
      | username | firstname | lastname |
      | robin    | Robin     | Finch    |
      | wren     | Wren      | Finch    |
      | jay      | Jay       | Finch    |
      | outsider | Kit       | Finch    |
      | teacher  | Taylor    | Finch    |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | robin    | SPEECH | student        |
      | wren     | SPEECH | student        |
      | jay      | SPEECH | student        |
      | outsider | SPEECH | student        |
      | teacher  | SPEECH | editingteacher |
    And the following "groups" exist:
      | idnumber | name       | course |
      | ab       | Pair Alder | SPEECH |
      | ac       | Pair Birch | SPEECH |
    And the following "group members" exist:
      | user  | group |
      | robin | ab    |
      | wren  | ab    |
      | robin | ac    |
      | jay   | ac    |
    And the following SmoothLingua lesson "Interview workshop" is published in "SPEECH":
      | id      | parent | type     | title         |
      | pair    |        | speaking | Interview     |
      | solo    |        | speaking | Personal talk |
      | earlier |        | speaking | Former talk   |
    And the SmoothLingua lesson "Interview workshop" has group mode "Visible groups"
    And I log in as "teacher"
    And I install speaking composition "Pair Alder" in "Pair" mode for "Interview" in "SPEECH" without rotation
    And I log out

  @javascript
  Scenario: S16 Only a manager can enable and disable common viewing
    Given I am on the "Interview workshop" "smoothlingua activity" page logged in as "robin"
    And I open the player speaking chat for "pair"
    And I send the speaking text "published pair proof"
    And I press speaking "Done"
    And I remember the speaking address as "completed pair"
    And I am on the "Interview workshop" "smoothlingua activity" page
    And I open the player speaking chat for "solo"
    And I send the speaking text "private personal proof"
    And I press speaking "Done"
    And I remember the speaking address as "completed personal"
    And I log out
    And I log in as "wren"
    And I visit the remembered speaking address "completed pair"
    And I send the speaking text "Wren published proof"
    And I press speaking "Done"
    And I log out
    And I log in as "teacher"
    And I open the speaking list in course "SPEECH"
    Then "Enable common results" "button" should exist
    And the speaking address "completed pair" should deny access without revealing "published pair proof"
    When I start a separate speaking session "reader" as "outsider" for "Kit Finch"
    And I open the speaking list in course "SPEECH"
    Then "Common results" "link" should not exist
    And "Enable common results" "button" should not exist
    And "Disable common results" "button" should not exist
    And the speaking address "completed pair" should deny access without revealing "published pair proof"
    And the speaking address "completed personal" should deny access without revealing "private personal proof"
    When I switch to speaking session "original" for "Taylor Finch"
    And I press "Enable common results"
    And I open the speaking list in course "SPEECH"
    Then "Disable common results" "button" should exist
    When I switch to speaking session "reader" for "Kit Finch"
    And I open the speaking list in course "SPEECH"
    And I select the speaking list tab "Common results"
    Then the speaking list should include "Interview" for "Pair Alder"
    And the speaking list should omit "Personal talk"
    When I open the speaking list chat for "Interview" in "Pair Alder"
    Then the speaking address should match "completed pair"
    And the speaking history should contain "published pair proof" once
    And the speaking chat should be read-only
    And I remember the speaking document
    When I switch to speaking session "original" for "Taylor Finch"
    And I press "Disable common results"
    And I switch to speaking session "reader" for "Kit Finch"
    Then the open speaking history should revoke access without revealing "published pair proof"
    And the speaking document should still be mounted
    When I open the speaking list in course "SPEECH"
    Then "Common results" "link" should not exist
    And the speaking list should omit "Interview"
    And the speaking address "completed pair" should deny access without revealing "published pair proof"
    When I switch to speaking session "original" for "Taylor Finch"
    And I log out
    And I log in as "robin"
    And I visit the remembered speaking address "completed pair"
    Then the speaking history should contain "published pair proof" once

  @javascript
  Scenario: S17 Common history keeps the inclusive published boundary while repeat work is open
    Given I am on the "Interview workshop" "smoothlingua activity" page logged in as "robin"
    And I open the player speaking chat for "pair"
    And I send speaking entries "1" to "50"
    And I press speaking "Done"
    Then the speaking status should show "Speaking work submitted."
    And I remember the speaking address as "published slice"
    And I log out
    And I log in as "wren"
    And I visit the remembered speaking address "published slice"
    And I send the speaking text "public edge"
    And I press speaking "Done"
    Then the speaking status should show "Speaking work submitted."
    And I log out
    And I log in as "teacher"
    And I open the speaking list in course "SPEECH"
    And I press "Enable common results"
    And I log out
    And I log in as "outsider"
    And I open the speaking list in course "SPEECH"
    And I select the speaking list tab "Common results"
    And I open the speaking list chat for "Interview" in "Pair Alder"
    Then the speaking history should contain "public edge" once
    And the speaking history should have "50" entries
    And I remember the speaking document
    When I start a separate speaking session "writer" as "robin" for "Robin Finch"
    And I visit the remembered speaking address "published slice"
    And I press speaking "Redo"
    And speaking "Send" should be available
    And I send the speaking text "new Robin repeat"
    And I log out
    And I log in as "wren"
    And I visit the remembered speaking address "published slice"
    And I press speaking "Redo"
    And speaking "Send" should be available
    And I send the speaking text "new Wren repeat"
    And I log out
    And I log in as "robin"
    And I visit the remembered speaking address "published slice"
    And I press speaking "Done"
    Then the speaking status should show "Speaking work submitted."
    And the speaking history should show these texts once in order "public edge|new Robin repeat|new Wren repeat"
    When I log out
    And I log in as "wren"
    And I open the speaking list in course "SPEECH"
    Then the speaking list should include "Interview" for "Pair Alder"
    When I switch to speaking session "original" for "Kit Finch"
    And I notice the next speaking refresh
    Then the speaking browser should complete another refresh
    And the speaking history should contain "public edge" once
    And the speaking history should omit "new Robin repeat"
    And the speaking history should omit "new Wren repeat"
    And the speaking document should still be mounted
    When I load earlier speaking messages
    Then the speaking history should contain "entry 01" once
    And the speaking history should contain "public edge" once
    And the speaking history should omit "new Robin repeat"
    And the speaking history should omit "new Wren repeat"
    When I visit the remembered speaking address "published slice"
    Then the speaking history should contain "public edge" once
    And the speaking history should omit "new Wren repeat"
    When I switch to speaking session "writer" for "Wren Finch"
    And I log out
    And I log in as "teacher"
    And I open the speaking list in course "SPEECH"
    And I press "Disable common results"
    And I press "Enable common results"
    And I switch to speaking session "original" for "Kit Finch"
    And I visit the remembered speaking address "published slice"
    Then the speaking history should contain "public edge" once
    And the speaking history should omit "new Robin repeat"
    And the speaking history should omit "new Wren repeat"
    And I remember the speaking document
    When I switch to speaking session "writer" for "Taylor Finch"
    And I log out
    And I log in as "wren"
    And I visit the remembered speaking address "published slice"
    And I press speaking "Done"
    And I switch to speaking session "original" for "Kit Finch"
    Then the speaking history should show these texts once in order "public edge|new Robin repeat|new Wren repeat"
    And the speaking chat should be read-only
    And the speaking document should still be mounted

  @javascript
  Scenario: S18 Revoked lesson access removes both open common and former-member histories
    Given I log in as "teacher"
    And I install speaking composition "Pair Alder" in "Pair" mode for "Former talk" in "SPEECH" without rotation
    And I open the speaking list in course "SPEECH"
    And I press "Enable common results"
    And I log out
    And I am on the "Interview workshop" "smoothlingua activity" page logged in as "robin"
    And I open the player speaking chat for "pair"
    And I send the speaking text "common lesson content"
    And I press speaking "Done"
    And I remember the speaking address as "common work"
    And I am on the "Interview workshop" "smoothlingua activity" page
    And I open the player speaking chat for "earlier"
    And I send the speaking text "former lesson content"
    And I remember the speaking address as "former work"
    And I log out
    And I log in as "wren"
    And I visit the remembered speaking address "common work"
    And I send the speaking text "finish this joint work"
    And I press speaking "Done"
    And I log out
    And I log in as "teacher"
    And I install speaking composition "Pair Birch" in "Pair" mode for "Former talk" in "SPEECH" without rotation
    And I log out
    And I log in as "outsider"
    And I open the speaking list in course "SPEECH"
    And I select the speaking list tab "Common results"
    And I open the speaking list chat for "Interview" in "Pair Alder"
    And I remember the speaking tab as "authorised common"
    And I remember the speaking document
    Then the speaking address "common work" with a chat ID from "former work" should deny access in another tab without "former lesson content"
    And the speaking document should still be mounted
    When I start a separate speaking session "former member" as "wren" for "Wren Finch"
    And I open the speaking list in course "SPEECH"
    And I select the speaking list tab "Chat history"
    And I open the speaking list chat for "Former talk" in "Pair Alder"
    Then the speaking address should match "former work"
    And the speaking history should contain "former lesson content" once
    And the speaking chat should be read-only
    And I remember the speaking document
    When the SmoothLingua lesson "Interview workshop" is hidden in Moodle
    Then the open speaking history should revoke access without revealing "former lesson content"
    And the speaking document should still be mounted
    When I open the speaking list in course "SPEECH"
    And I select the speaking list tab "Chat history"
    Then the speaking list should omit "Former talk"
    And the speaking address "former work" should deny access without revealing "former lesson content" when Moodle hides the activity
    When I switch to speaking session "original" for "Kit Finch"
    Then the open speaking history should revoke access without revealing "common lesson content"
    And the speaking document should still be mounted
    When I open the speaking list in course "SPEECH"
    And I select the speaking list tab "Common results"
    Then the speaking list should omit "Interview"
    And the speaking address "common work" should deny access without revealing "common lesson content" when Moodle hides the activity
