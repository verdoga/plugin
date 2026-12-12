@mod @mod_smoothlingua @mod_smoothlingua_speaking
Feature: Role changes and obsolete speaking forms in SmoothLingua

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
      | abc      | Trio Elm   | SPEECH |
    And the following "group members" exist:
      | user  | group |
      | robin | ab    |
      | wren  | ab    |
      | robin | abc   |
      | wren  | abc   |
      | jay   | abc   |

  @javascript
  Scenario: S10 Each speaking node has a separate chat and only its own branch can submit
    Given the following SmoothLingua lesson "Field routes" is published in "SPEECH":
      | id     | parent | type     | title                  |
      | routes |        | variants | Speaking routes        |
      | north  | routes | variant  | North                  |
      | map    | north  | text     | Confidential north map |
      | xone   | north  | speaking | North first talk       |
      | xtwo   | north  | speaking | North second talk      |
      | south  | routes | variant  | South                  |
      | yone   | south  | speaking | South talk             |
    And the SmoothLingua lesson "Field routes" has group mode "Visible groups"
    And I log in as "teacher"
    And I install speaking composition "Pair Alder" in "Pair" mode for "Speaking routes" in "SPEECH" with rotation
    And I log out
    When I identify the speaking learner for "xone" in "Field routes" from "robin,wren" as "north learner"
    And I open the player speaking chat for "xone"
    And I send the speaking text "first north obligation"
    And I remember the speaking address as "north first"
    And I am on the "Field routes" "smoothlingua activity" page
    And I choose the SmoothLingua composition "Pair Alder"
    And I open the player speaking chat for "xtwo"
    And I send the speaking text "second north obligation"
    And I remember the speaking address as "north second"
    And I log out
    And I identify the speaking learner for "yone" in "Field routes" from "robin,wren" as "south learner"
    And I open the player speaking chat for "yone"
    And I send the speaking text "south obligation"
    And I remember the speaking address as "south"
    Then speaking addresses "north first" and "north second" should have different "nodeid,chatid"
    And speaking addresses "north first" and "south" should have different "nodeid,chatid"
    And speaking addresses "north second" and "south" should have different "nodeid,chatid"
    And speaking addresses "north first" and "north second" should have identical "assignmentid"
    And speaking addresses "north first" and "south" should have identical "assignmentid"
    And the speaking history should have "1" role entries for "Pass 1"
    When I open the speaking list in course "SPEECH"
    Then the speaking list should include "North first talk" for "Pair Alder"
    And the speaking list should include "North second talk" for "Pair Alder"
    And the speaking list should include "South talk" for "Pair Alder"
    When I open the speaking list chat for "North first talk" in "Pair Alder"
    Then the speaking address should match "north first"
    And the speaking history should have "1" role entries for "Pass 1"
    And the speaking history should contain "first north obligation" once
    And speaking "Done" should be unavailable
    And speaking "Redo" should be unavailable
    And I should not see "Confidential north map" in the "[data-speaking-chat]" "css_element"
    When I send the speaking text "a partner can still talk here"
    Then speaking "Done" should be unavailable
    When I visit the remembered speaking address "south"
    And I press speaking "Done"
    And speaking "Redo" should be available
    And I log out
    And I log in as the remembered speaking learner "north learner"
    And I open the speaking list in course "SPEECH"
    Then the speaking list should include "North first talk" for "Pair Alder"
    And the speaking list should include "North second talk" for "Pair Alder"
    And the speaking list should include "South talk" for "Pair Alder"
    When I open the speaking list chat for "North first talk" in "Pair Alder"
    And I press speaking "Done"
    Then speaking "Redo" should be available
    And speaking "Swap roles" should be unavailable
    When I visit the remembered speaking address "north second"
    Then the speaking history should have "1" role entries for "Pass 1"
    When I press speaking "Done"
    Then speaking "Swap roles" should be available
    When I log out
    And I log in as the remembered speaking learner "south learner"
    And I visit the remembered speaking address "south"
    Then speaking "Swap roles" should be available
    When I log out
    And I log in as "robin"
    And I visit the remembered speaking address "north first"
    And I remember the speaking document
    And I start a separate speaking session "wren" as "wren" for "Wren Finch"
    And I visit the remembered speaking address "south"
    And I remember the speaking document
    And I switch to speaking session "original" for "Robin Finch"
    And Robin and Wren confirm the role swap concurrently from different speaking chats
    Then the speaking chat should show "Pass 2 of 2" as its "pass"
    And the speaking history should have "1" role entries for "Pass 2"
    And the speaking address should match "north first"
    And the speaking document should still be mounted
    When I switch to speaking session "wren" for "Wren Finch"
    Then the speaking chat should show "Pass 2 of 2" as its "pass"
    And the speaking history should have "1" role entries for "Pass 2"
    And the speaking address should match "south"
    And the speaking document should still be mounted
    When I visit the remembered speaking address "north second"
    Then the speaking chat should show "Pass 2 of 2" as its "pass"
    And the speaking history should have "1" role entries for "Pass 2"
    And the speaking address should match "north second"

  @javascript
  Scenario: S11 A rotating pair shifts once across two existing branch chats
    Given the following SmoothLingua lesson "Field routes" is published in "SPEECH":
      | id     | parent | type     | title           |
      | routes |        | variants | Speaking routes |
      | north  | routes | variant  | North           |
      | xone   | north  | speaking | North talk      |
      | south  | routes | variant  | South           |
      | yone   | south  | speaking | South talk      |
    And the SmoothLingua lesson "Field routes" has group mode "Visible groups"
    And I log in as "teacher"
    And I install speaking composition "Pair Alder" in "Pair" mode for "Speaking routes" in "SPEECH" with rotation
    And I open the speaking list in course "SPEECH"
    And I press "Enable common results"
    And I log out
    And I am on the "Field routes" "smoothlingua activity" page logged in as "robin"
    And I choose the SmoothLingua composition "Pair Alder"
    And I remember the player speaking branch with source "xone" or "yone" as "robin first"
    And I open the remembered player speaking branch "robin first"
    And I send the speaking text "Robin original branch"
    And I press speaking "Done"
    And I remember the speaking address as "robin branch"
    And I remember the speaking tab as "robin first tab"
    And I remember the speaking document
    When I start a separate speaking session "wren" as "wren" for "Wren Finch"
    And I am on the "Field routes" "smoothlingua activity" page
    And I choose the SmoothLingua composition "Pair Alder"
    And I remember the player speaking branch with source "xone" or "yone" as "wren first"
    And I open the remembered player speaking branch "wren first"
    And I remember the speaking address as "wren empty branch"
    When I switch to speaking session "original" for "Robin Finch"
    And I visit the remembered speaking address "wren empty branch" in a new tab named "robin other tab"
    And I remember the speaking document
    Then the speaking history should have "0" entries
    When Robin and Wren send their first text concurrently in the two open speaking sessions
    Then the speaking history should contain "Robin first text in the other branch" once
    And the speaking history should contain "Wren original branch" once
    And the speaking history should have "1" role entries for "Pass 1"
    And the speaking history should have "3" entries
    And I remember the speaking address as "wren branch"
    And speaking addresses "robin branch" and "wren branch" should have different "nodeid,chatid"
    And speaking addresses "robin branch" and "wren branch" should have identical "assignmentid"
    And the speaking document should still be mounted
    When I switch to speaking session "wren" for "Wren Finch"
    Then the speaking address should match "wren branch"
    And the speaking history should contain "Robin first text in the other branch" once
    And the speaking history should contain "Wren original branch" once
    And the speaking history should have "3" entries
    When I press speaking "Done"
    Then the speaking chat should show "Pass 1 of 2" as its "pass"
    And speaking "Swap roles" should be available
    When I switch to speaking session "original" for "Robin Finch"
    And I switch to the speaking tab "robin first tab"
    And I press speaking "Swap roles"
    And I switch to the speaking tab "robin other tab"
    Then the speaking chat should show "Pass 1 of 2" as its "pass"
    And speaking "Swap roles" should be unavailable
    And the speaking document should still be mounted
    When I switch to speaking session "wren" for "Wren Finch"
    And I press speaking "Swap roles"
    Then the speaking chat should show "Pass 2 of 2" as its "pass"
    And the speaking history should have "1" role entries for "Pass 2"
    And speaking "Done" should be unavailable
    When I switch to speaking session "original" for "Robin Finch"
    Then the speaking chat should show "Pass 2 of 2" as its "pass"
    And the speaking address should match "wren branch"
    And the speaking history should show these texts once in order "Wren original branch|Pass 2"
    And the speaking history should have "1" role entries for "Pass 2"
    And speaking "Done" should be unavailable
    And the speaking document should still be mounted
    When I switch to the speaking tab "robin first tab"
    Then the speaking chat should show "Pass 2 of 2" as its "pass"
    And the speaking address should match "robin branch"
    And the speaking history should show these texts once in order "Robin original branch|Pass 2"
    And the speaking history should have "1" role entries for "Pass 2"
    And the speaking document should still be mounted
    When I switch to the speaking tab "robin other tab"
    And I send the speaking text "Robin exchanged branch"
    And I press speaking "Done"
    Then the speaking history should show these texts once in order "Pass 2|Robin exchanged branch"
    When I open the speaking list in course "SPEECH"
    Then the speaking list should include "North talk" for "Pair Alder"
    And the speaking list should include "South talk" for "Pair Alder"
    When I log out
    And I log in as "outsider"
    Then the speaking address "robin branch" should deny access without revealing "Robin original branch"
    And the speaking address "wren branch" should deny access without revealing "Wren original branch"
    When I switch to speaking session "wren" for "Wren Finch"
    And I visit the remembered speaking address "robin branch"
    And I send the speaking text "Wren exchanged branch"
    And I press speaking "Done"
    Then the speaking chat should show "Pass 2 of 2" as its "pass"
    And speaking "Swap roles" should be unavailable
    When I open the speaking list in course "SPEECH"
    Then the speaking list should omit "North talk" for "Pair Alder"
    And the speaking list should omit "South talk" for "Pair Alder"
    When I switch to speaking session "original" for "Kit Finch"
    And I open the speaking list in course "SPEECH"
    And I select the speaking list tab "Common results"
    Then the speaking list should include "North talk" for "Pair Alder"
    And the speaking list should include "South talk" for "Pair Alder"
    When I visit the remembered speaking address "robin branch"
    Then the speaking history should contain "Wren exchanged branch" once
    And the speaking chat should be read-only

  Scenario: S12 Three learners exchange roles twice and publish only after the final submission
    Given the following SmoothLingua lesson "Round table" is published in "SPEECH":
      | id    | parent | type     | title       |
      | intro |        | speaking | Round table |
    And the SmoothLingua lesson "Round table" has group mode "Visible groups"
    And I log in as "teacher"
    And I install speaking composition "Trio Elm" in "Group" mode for "Round table" in "SPEECH" with rotation
    And I open the speaking list in course "SPEECH"
    And I press "Enable common results"
    And I log out
    And I am on the "Round table" "smoothlingua activity" page logged in as "robin"
    And I open the player speaking chat for "intro"
    And I send the speaking text "opening round table"
    And I remember the speaking address as "round table"
    And I log out
    When the speaking learners "robin,wren,jay" send and submit in pass "1" of "round table"
    And the speaking learners "robin,wren" confirm the shift in "round table"
    And I log in as "jay"
    And I visit the remembered speaking address "round table"
    Then the speaking chat should show "Pass 1 of 3" as its "pass"
    And the speaking history should have "0" role entries for "Pass 2"
    When I log out
    And I log in as "outsider"
    And I open the speaking list in course "SPEECH"
    And I select the speaking list tab "Common results"
    Then the speaking list should omit "Round table" for "Trio Elm"
    When I log out
    And the speaking learners "jay" confirm the shift in "round table"
    And the speaking learners "robin,wren,jay" send and submit in pass "2" of "round table"
    And the speaking learners "robin,wren,jay" confirm the shift in "round table"
    And the speaking learners "robin,wren" send and submit in pass "3" of "round table"
    And I log in as "outsider"
    Then the speaking address "round table" should deny access without revealing "opening round table"
    When I log out
    And the speaking learners "jay" send and submit in pass "3" of "round table"
    Then speaking learner "robin" should have held three different roles
    And speaking learner "wren" should have held three different roles
    And speaking learner "jay" should have held three different roles
    When I log in as "jay"
    And I visit the remembered speaking address "round table"
    Then the speaking chat should show "Pass 3 of 3" as its "pass"
    And speaking "Swap roles" should be unavailable
    And the speaking history should have "1" role entries for "Pass 1"
    And the speaking history should have "1" role entries for "Pass 2"
    And the speaking history should have "1" role entries for "Pass 3"
    And the speaking history should show these texts once in order "Pass 1|Pass 2|Pass 3"
    When I log out
    And I log in as "outsider"
    And I open the speaking list in course "SPEECH"
    And I select the speaking list tab "Common results"
    And I open the speaking list chat for "Round table" in "Trio Elm"
    Then the speaking address should match "round table"
    And the speaking history should contain "jay proof in pass 3" once
    And the speaking chat should be read-only

  Scenario Outline: S13 An unsubmitted stale HTML form cannot act on the new work
    Given the following SmoothLingua lesson "Field talk" is published in "SPEECH":
      | id       | parent | type     | title     |
      | pairtalk |        | speaking | Pair talk |
      | solotalk |        | speaking | Solo talk |
    And the SmoothLingua lesson "Field talk" has group mode "Visible groups"
    And I log in as "teacher"
    And I install speaking composition "Pair Alder" in "Pair" mode for "Pair talk" in "SPEECH" with rotation
    And I log out
    And I am on the "Field talk" "smoothlingua activity" page logged in as "robin"
    And I open the player speaking chat for "<source>"
    And I send the speaking text "original proof"
    And I remember the speaking address as "stale form chat"
    And speaking "<form>" should be available
    When I start a separate speaking session "fresh" as "robin" for "Robin Finch"
    And I move speaking work beyond the HTML "<form>" form at "stale form chat"
    And I switch to speaking session "original" for "Robin Finch"
    And I submit the retained speaking "<form>" form
    Then the stale speaking "<form>" form should show the current-work link
    And the speaking history should omit "stale text must never appear"
    When I follow the speaking link to current work
    And I open the player speaking chat for "<source>"
    Then the speaking address should match "stale form chat"
    And the speaking history should omit "stale text must never appear"
    And speaking "Redo" should be unavailable
    And speaking "<action>" should be available

    Examples:
      | source   | form | action |
      | pairtalk | Send | Send   |
      | solotalk | Done | Done   |

  Scenario: S21 A materials-only branch must qualify before both members can swap
    Given the following SmoothLingua lesson "Field study" is published in "SPEECH":
      | id     | parent | type     | title              |
      | routes |        | variants | Field study routes |
      | north  | routes | variant  | North              |
      | talk   | north  | speaking | North talk         |
      | south  | routes | variant  | South              |
      | notes  | south  | file     | South field notes  |
    And the SmoothLingua lesson "Field study" has group mode "Visible groups"
    And I log in as "teacher"
    And I install speaking composition "Pair Alder" in "Pair" mode for "Field study routes" in "SPEECH" with rotation
    And I log out
    When I identify the speaking learner for "talk" in "Field study" from "robin,wren" as "talk learner"
    And I open the player speaking chat for "talk"
    And I send the speaking text "speaking leg of field study"
    And I press speaking "Done"
    And I remember the speaking address as "mixed material"
    Then speaking "Swap roles" should be unavailable
    When I log out
    And I log in as the other speaking learner from "robin,wren" beside "talk learner"
    And I am on the "Field study" "smoothlingua activity" page
    And I choose the SmoothLingua composition "Pair Alder"
    And I press "Confirm material viewed"
    Then SmoothLingua swap for "Pair Alder" should be available
    When I visit the remembered speaking address "mixed material"
    Then speaking "Swap roles" should be available
    When I log out
    And I log in as the remembered speaking learner "talk learner"
    And I visit the remembered speaking address "mixed material"
    Then speaking "Swap roles" should be available
