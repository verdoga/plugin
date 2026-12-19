@mod @mod_smoothlingua @mod_smoothlingua_speaking
Feature: Assigned SmoothLingua speaking chats belong to the appropriate learners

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
      | abc      | Trio Elm   | SPEECH |
      | bc       | Pair Ash   | SPEECH |
      | bcd      | Trio Oak   | SPEECH |
    And the following "group members" exist:
      | user     | group |
      | robin    | ab    |
      | wren     | ab    |
      | robin    | ac    |
      | jay      | ac    |
      | robin    | abc   |
      | wren     | abc   |
      | jay      | abc   |
      | wren     | bc    |
      | jay      | bc    |
      | wren     | bcd   |
      | jay      | bcd   |
      | outsider | bcd   |
    And the following "groupings" exist:
      | course | idnumber | name           |
      | SPEECH | meeting  | Speaking group |
    And the following "grouping groups" exist:
      | grouping | group |
      | meeting  | ab    |
      | meeting  | abc   |
      | meeting  | bc    |
      | meeting  | bcd   |
    And the following SmoothLingua lesson "Introductions" is published in "SPEECH":
      | id    | parent | type     | title        |
      | intro |        | speaking | Introduce me |
    And the SmoothLingua lesson "Introductions" has group mode "Visible groups"

  Scenario Outline: S03 Effective no-groups mode keeps personal ownership
    Given the following SmoothLingua lesson "Routes" is published in "SPEECH":
      | id     | parent | type     | title        |
      | routes |        | variants | Local routes |
      | north  | routes | variant  | North        |
      | talk   | north  | speaking | North talk   |
      | south  | routes | variant  | South        |
      | west   | routes | variant  | West         |
    And the SmoothLingua lesson "Routes" has group mode "Visible groups"
    And I log in as "teacher"
    And I install speaking composition "<group>" in "<mode>" mode for "<target>" in "SPEECH" without rotation
    And I log out
    And no groups are effective for "<lesson>" in course "SPEECH" through "<setting>"
    When I am on the "<lesson>" "smoothlingua activity" page logged in as "robin"
    And I choose the personal speaking branch "North" if displayed
    And I open the player speaking chat for "<source>"
    Then the speaking page should show "<title>" as an empty personal chat
    And speaking "Swap roles" should be unavailable
    When I send the speaking text "Robins personal message"
    And I remember the speaking address as "Robins no-groups chat"
    And I log out
    And I am on the "<lesson>" "smoothlingua activity" page logged in as "wren"
    And I choose the personal speaking branch "North" if displayed
    And I open the player speaking chat for "<source>"
    Then the speaking page should show "<title>" as an empty personal chat
    And speaking "Swap roles" should be unavailable
    When I send the speaking text "Wrens personal message"
    And I remember the speaking address as "Wrens no-groups chat"
    Then speaking addresses "Robins no-groups chat" and "Wrens no-groups chat" should have different "chatid"
    And the speaking history should omit "Robins personal message"
    And the speaking address "Robins no-groups chat" should deny access without revealing "Robins personal message"
    When I log out
    And I log in as "robin"
    And I visit the remembered speaking address "Robins no-groups chat"
    Then the speaking address "Wrens no-groups chat" should deny access without revealing "Wrens personal message"
    When I press speaking "Done"
    Then speaking "Redo" should be available

    Examples: Activity group mode with an ordinary HTML chat
      | setting  | target       | mode | group      | lesson        | source | title        |
      | activity | Introduce me | Pair | Pair Alder | Introductions | intro  | Introduce me |

    @javascript
    Examples: Forced course group mode with the player branch selector
      | setting | target       | mode  | group    | lesson | source | title      |
      | course  | Local routes | Group | Trio Elm | Routes | talk   | North talk |

  Scenario Outline: S04 A joint chat waits until the learner has an eligible composition
    Given the SmoothLingua lesson "Introductions" uses Moodle grouping "Speaking group"
    And I log in as "teacher"
    And I install speaking composition "<other>" in "<mode>" mode for "Introduce me" in "SPEECH" without rotation
    And I log out
    When I am on the "Introductions" "smoothlingua activity" page logged in as "robin"
    Then "Show in chat" "link" should not exist
    And the player should show a waiting speaking assignment
    When I log out
    And I log in as "teacher"
    And I install speaking composition "<mine>" in "<mode>" mode for "Introduce me" in "SPEECH" without rotation
    And I log out
    And I am on the "Introductions" "smoothlingua activity" page logged in as "robin"
    And I open the player speaking chat for "intro"
    Then the speaking page should show "Introduce me" as an empty joint chat

    Examples:
      | mode  | other    | mine       |
      | Pair  | Pair Ash | Pair Alder |
      | Group | Trio Oak | Trio Elm   |

  Scenario: S05 Two assignments give the same learner independent speaking chats
    Given I log in as "teacher"
    And I install speaking composition "Pair Alder,Pair Birch" in "Pair" mode for "Introduce me" in "SPEECH" without rotation
    And I log out
    And I am on the "Introductions" "smoothlingua activity" page logged in as "robin"
    When I open the player speaking chat for "intro" in "Pair Alder"
    And I send the speaking text "Alder conversation only"
    And I remember the speaking address as "alder"
    Then the speaking history should have "1" day headings and timed messages by "Language lesson|Robin Finch"
    When I am on the "Introductions" "smoothlingua activity" page
    And I open the player speaking chat for "intro" in "Pair Birch"
    Then speaking "Done" should be unavailable
    When I send the speaking text "Birch conversation only"
    And I remember the speaking address as "birch"
    Then the speaking history should have "1" day headings and timed messages by "Language lesson|Robin Finch"
    And the speaking history should omit "Alder conversation only"
    And speaking addresses "alder" and "birch" should have identical "cmid,nodeid"
    And speaking addresses "alder" and "birch" should have different "assignmentid,chatid"
    When I open the speaking list in course "SPEECH"
    Then the speaking row for "Introduce me" in "Pair Alder" should show "Wren Finch"
    And the speaking row for "Introduce me" in "Pair Birch" should show "Jay Finch"
    When I open the speaking list chat for "Introduce me" in "Pair Alder"
    And I press speaking "Done"
    And I open the speaking list in course "SPEECH"
    Then the speaking list should omit "Introduce me" for "Pair Alder"
    And the speaking list should include "Introduce me" for "Pair Birch"
    When I log out
    And I log in as "wren"
    And I open the speaking list in course "SPEECH"
    And I open the speaking list chat for "Introduce me" in "Pair Alder"
    Then the speaking history should contain "Alder conversation only" once
    And the speaking history should omit "Birch conversation only"
    When I log out
    And I log in as "jay"
    And I open the speaking list in course "SPEECH"
    And I open the speaking list chat for "Introduce me" in "Pair Birch"
    Then the speaking history should contain "Birch conversation only" once
    And the speaking history should omit "Alder conversation only"
    And the speaking address "alder" should deny access without revealing "Alder conversation only"

  Scenario: S06 A partner's message cannot supply personal proof before or after Redo
    Given I log in as "teacher"
    And I install speaking composition "Pair Alder" in "Pair" mode for "Introduce me" in "SPEECH" without rotation
    And I log out
    And I am on the "Introductions" "smoothlingua activity" page logged in as "robin"
    And I open the player speaking chat for "intro"
    When I send the speaking text "Robin first proof"
    And I press speaking "Done"
    And I remember the speaking address as "Alder repeat"
    And I open the speaking list in course "SPEECH"
    Then the speaking list should omit "Introduce me" for "Pair Alder"
    When I log out
    And I log in as "wren"
    And I open the speaking list in course "SPEECH"
    Then the speaking list should include "Introduce me" for "Pair Alder"
    When I open the speaking list chat for "Introduce me" in "Pair Alder"
    Then the speaking history should have "1" day headings and timed messages by "Language lesson|Robin Finch"
    And speaking "Done" should be unavailable
    When I log out
    And I log in as "robin"
    And I visit the remembered speaking address "Alder repeat"
    And I press speaking "Redo"
    Then speaking "Done" should be unavailable
    When I log out
    And I log in as "wren"
    And I visit the remembered speaking address "Alder repeat"
    And I send the speaking text "Wren sole proof"
    And I press speaking "Done"
    When I log out
    And I log in as "robin"
    And I visit the remembered speaking address "Alder repeat"
    Then the speaking history should show these texts once in order "Robin first proof|Wren sole proof"
    And speaking "Done" should be unavailable
    When I send the speaking text "Robin second proof"
    And I press speaking "Done"
    Then the speaking history should show these texts once in order "Robin first proof|Wren sole proof|Robin second proof"
    And the speaking history should have "4" entries
    And speaking "Swap roles" should be unavailable

  @javascript
  Scenario: S08 Another learner receives new text without losing the draft or focus
    Given I log in as "teacher"
    And I install speaking composition "Pair Alder" in "Pair" mode for "Introduce me" in "SPEECH" without rotation
    And I log out
    And I am on the "Introductions" "smoothlingua activity" page logged in as "wren"
    And I open the player speaking chat for "intro"
    And I remember the speaking document
    And I enter "draft from Wren" in the speaking message field
    And I focus the speaking message field
    And I remember the speaking scroll position
    When I start a separate speaking session "robin" as "robin" for "Robin Finch"
    And I am on the "Introductions" "smoothlingua activity" page
    And I open the player speaking chat for "intro"
    And I send the speaking text "first live message"
    And I enter "0" in the speaking message field
    And I press speaking "Send"
    And the speaking history should contain the exact message "0" from "Robin Finch" once
    And I send the speaking text "second live message"
    And I remember the speaking address as "live pair"
    And I remember the speaking document
    And I switch to speaking session "original" for "Wren Finch"
    Then the speaking history should show these texts once in order "first live message|second live message"
    And the speaking history should contain the exact message "0" from "Robin Finch" once
    And the speaking history should have "1" day headings and timed messages by "Language lesson|Robin Finch|Robin Finch|Robin Finch"
    And the speaking status should announce new messages
    And the speaking draft should still be "draft from Wren"
    And the speaking message field should keep focus
    And the speaking scroll position should be unchanged
    And the speaking document should still be mounted
    And the speaking address should match "live pair"
    And speaking "Done" should be unavailable
    When I press speaking "Send"
    And I switch to speaking session "robin" for "Robin Finch"
    Then the speaking history should contain "draft from Wren" once
    And the speaking document should still be mounted
    And the speaking address should match "live pair"

  Scenario: S14 A replacement pair cannot inherit the old conversation
    Given I log in as "teacher"
    And I install speaking composition "Pair Alder" in "Pair" mode for "Introduce me" in "SPEECH" without rotation
    And I log out
    And I am on the "Introductions" "smoothlingua activity" page logged in as "robin"
    And I open the player speaking chat for "intro"
    And I send the speaking text "former pair conversation"
    And I press speaking "Done"
    And I remember the speaking address as "former"
    When I log out
    And I log in as "teacher"
    And I install speaking composition "Pair Birch" in "Pair" mode for "Introduce me" in "SPEECH" without rotation
    And I log out
    And I log in as "robin"
    And I open the speaking list in course "SPEECH"
    Then the speaking list should omit "Introduce me" for "Pair Alder"
    When I select the speaking list tab "Chat history"
    And I open the speaking list chat for "Introduce me" in "Pair Alder"
    Then the speaking address should match "former"
    And the speaking history should contain "former pair conversation" once
    And the speaking chat should be read-only
    When I am on the "Introductions" "smoothlingua activity" page
    And I open the player speaking chat for "intro"
    Then the speaking page should show "Introduce me" as an empty joint chat
    And speaking "Done" should be unavailable
    When I send the speaking text "replacement pair conversation"
    And I remember the speaking address as "replacement"
    Then speaking addresses "former" and "replacement" should have different "assignmentid,chatid"
    And the speaking history should omit "former pair conversation"
    When I log out
    And I log in as "wren"
    And I visit the remembered speaking address "former"
    Then the speaking history should contain "former pair conversation" once
    And the speaking chat should be read-only
    And the speaking address "replacement" should deny access without revealing "replacement pair conversation"
    When I log out
    And I log in as "jay"
    And I visit the remembered speaking address "replacement"
    Then the speaking address "former" should deny access without revealing "former pair conversation"
    When the SmoothLingua lesson "Introductions" has group mode "No groups"
    And I am on the "Introductions" "smoothlingua activity" page
    And I open the player speaking chat for "intro"
    Then the speaking page should show "Introduce me" as an empty personal chat
    When I visit the remembered speaking address "replacement"
    Then the speaking history should contain "replacement pair conversation" once
    And the speaking chat should be read-only

  @javascript
  Scenario: S20 An absent partner receives one Moodle notification linking to the saved chat
    Given the following config values are set as admin:
      | message_provider_mod_smoothlingua_speakingmessage_enabled | popup | message |
    And I log in as "teacher"
    And I install speaking composition "Pair Alder" in "Pair" mode for "Introduce me" in "SPEECH" without rotation
    And I log out
    And I am on the "Introductions" "smoothlingua activity" page logged in as "robin"
    And I open the player speaking chat for "intro"
    When I send the speaking text "private notification payload"
    And I remember the speaking address as "notice destination"
    And I run all adhoc tasks
    Then Moodle should show "0" notifications about new speaking messages
    When I log out
    And I log in as "outsider"
    Then Moodle should show "0" notifications about new speaking messages
    When I log out
    And I log in as "wren"
    Then Moodle should show "1" notifications about new speaking messages
    When I follow the Moodle notification to speaking address "notice destination" without revealing "private notification payload"
    Then the speaking address should match "notice destination"
    And the speaking history should contain "private notification payload" once
