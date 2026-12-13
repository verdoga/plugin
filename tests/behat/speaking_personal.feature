@mod @mod_smoothlingua @mod_smoothlingua_speaking
Feature: Personal text speaking practice in SmoothLingua

  Background:
    Given the following "courses" exist:
      | shortname | fullname        | enablecompletion |
      | SPEECH    | Speaking course | 1                |
    And the following "users" exist:
      | username | firstname | lastname |
      | robin    | Robin     | Finch    |
      | teacher  | Taylor    | Finch    |
    And the following "course enrolments" exist:
      | user    | course | role           |
      | robin   | SPEECH | student        |
      | teacher | SPEECH | editingteacher |
    And the following SmoothLingua lesson "Introductions" is published in "SPEECH":
      | id    | parent | type     | title         |
      | intro |        | speaking | Introduce me |

  @javascript
  Scenario: S01 The first transition opens a Moodle tab and accepts plain text
    Given I am on the "Introductions" "smoothlingua activity" page logged in as "robin"
    When I open the player speaking chat for "intro"
    Then the speaking page should show "Introduce me" as an empty personal chat
    And speaking "Done" should be unavailable
    And I return to the speaking player tab
    And I open the speaking list in course "SPEECH"
    And the speaking list should omit "Introduce me"
    When I am on the "Introductions" "smoothlingua activity" page
    And I open the player speaking chat for "intro"
    And I enter "   " in the speaking message field
    And I press speaking "Send"
    Then the speaking chat should show a text error
    And the speaking page should show "Introduce me" as an empty personal chat
    And speaking "Send" should be available
    When I send this speaking text using the keyboard:
      """
      Literal <b>Пример</b> & 2
      Second line
      """
    Then the speaking status should show "Message sent."
    And the speaking page should show "Introduce me" as a saved personal chat
    And the stored speaking text should be literal and multiline:
      """
      Literal <b>Пример</b> & 2
      Second line
      """
    And the speaking history should have "1" day headings and timed messages by "Robin Finch"
    And speaking "Done" should be available
    And the speaking chat should omit attachment, emoji and reaction actions
    And I remember the speaking address as "first saved"
    When I return to the speaking player tab
    And I open the player speaking chat for "intro"
    Then the speaking address should match "first saved"
    And the speaking history should have "1" entries

  Scenario: S02 An ordinary HTML form submits and reopens personal work
    Given the SmoothLingua lesson "Introductions" tracks completion of all work
    And I am on the "Introductions" "smoothlingua activity" page logged in as "robin"
    And I open the player speaking chat for "intro"
    When I enter "0" in the speaking message field
    And I press speaking "Send"
    Then the speaking history should contain the exact message "0" from "Robin Finch" once
    When I send the speaking text "first personal proof"
    And I remember the speaking address as "personal history"
    And I open the speaking list in course "SPEECH"
    Then the speaking row for "Introduce me" in "" should show "Introductions"
    When I open the speaking list chat for "Introduce me"
    Then the speaking address should match "personal history"
    When I press speaking "Done"
    Then the speaking status should show "Speaking work submitted."
    And the speaking address should match "personal history"
    And speaking "Redo" should be available
    And speaking "Send" should be unavailable
    And I am on the "Introductions" "smoothlingua activity" page
    And the player speaking row for "intro" should show "Submitted"
    And I remember the only listed accepted speaking work as "first accepted work"
    When I open the speaking list in course "SPEECH"
    Then the speaking list should omit "Introduce me"
    When I select the speaking list tab "Chat history"
    And I open the speaking list chat for "Introduce me"
    Then the speaking address should match "personal history"
    When I press speaking "Redo"
    Then the speaking status should show "Speaking work reopened."
    And speaking "Send" should be available
    And speaking "Done" should be unavailable
    And I am on the "Introductions" "smoothlingua activity" page
    And the player speaking row for "intro" should show "Submitted"
    When I open the speaking list in course "SPEECH"
    And I open the speaking list chat for "Introduce me"
    And I send the speaking text "second personal proof"
    And I press speaking "Done"
    Then the speaking history should show these texts once in order "first personal proof|second personal proof"
    And the speaking history should contain the exact message "0" from "Robin Finch" once
    And the speaking address should match "personal history"
    When I open the speaking list in course "SPEECH"
    Then the speaking list should omit "Introduce me"
    When I am on the "Introductions" "smoothlingua activity" page
    And I open the listed accepted speaking work "first accepted work"
    Then I should see "Accepted work" in the "[role='main']" "css_element"
    And the speaking history should contain the exact message "0" from "Robin Finch" once
    And the speaking history should contain "first personal proof" once
    And the speaking history should omit "second personal proof"
    And "[data-speaking-chat], [data-speaking-form]" "css_element" should not exist in the "[role='main']" "css_element"
    And "Send" "button" should not exist in the "[role='main']" "css_element"
    And "Redo" "button" should not exist in the "[role='main']" "css_element"

  @javascript
  Scenario: S07 An already open empty tab receives the canonical address and new actions
    Given I am on the "Introductions" "smoothlingua activity" page logged in as "robin"
    And I open the player speaking chat for "intro"
    And I remember the speaking tab as "writer"
    And I return to the speaking player tab
    And I open the player speaking chat for "intro"
    And I remember the speaking tab as "reader"
    And the speaking page should show "Introduce me" as an empty personal chat
    And I enter "leave this draft unsent" in the speaking message field
    And I focus the speaking message field
    And I remember the speaking document
    When I switch to the speaking tab "writer"
    And I send the speaking text "committed from the first tab"
    And I remember the speaking address as "canonical"
    And I switch to the speaking tab "reader"
    Then the speaking history should contain "committed from the first tab" once
    And the speaking address should match "canonical"
    And the speaking draft should still be "leave this draft unsent"
    And speaking "Done" should be available
    And the speaking document should still be mounted
    When I switch to the speaking tab "writer"
    And I press speaking "Done"
    And I switch to the speaking tab "reader"
    Then speaking "Redo" should be available
    And speaking "Send" should be unavailable
    And the speaking focus should remain useful
    And the speaking draft should still be "leave this draft unsent"
    And the speaking history should omit "leave this draft unsent"
    And the speaking document should still be mounted
    When I switch to the speaking tab "writer"
    And I press speaking "Redo"
    And I switch to the speaking tab "reader"
    Then speaking "Send" should be available
    And speaking "Done" should be unavailable
    And the read-only speaking draft should preserve "leave this draft unsent" and the reopened composer should be empty
    And the speaking document should still be mounted

  Scenario: S15 A revised publication retains work at the same permanent node
    Given the SmoothLingua lesson "Introductions" tracks completion of all work
    And I am on the "Introductions" "smoothlingua activity" page logged in as "robin"
    And I open the player speaking chat for "intro"
    And I send the speaking text "original permanent node proof"
    And I press speaking "Done"
    And I remember the speaking address as "initial node"
    When the following SmoothLingua lesson "Introductions" is published in "SPEECH":
      | id    | parent | type     | title                  |
      | notes |        | text     | New practice notes     |
      | intro |        | speaking | Introduce me           |
    And I am on the "Introductions" "smoothlingua activity" page
    Then the player speaking row for "intro" should show "Submitted"
    When I open the player speaking chat for "intro"
    Then the speaking address should match "initial node"
    And the speaking history should contain "original permanent node proof" once
    And speaking "Redo" should be available
    When the following SmoothLingua lesson "Introductions" is published in "SPEECH":
      | id      | parent | type     | title        |
      | replace |        | speaking | Introduce me |
    And I am on the "Introductions" "smoothlingua activity" page
    Then the player speaking row for "replace" should show "Submission pending"
    When I open the player speaking chat for "replace"
    Then the speaking page should show "Introduce me" as an empty personal chat
    When I send the speaking text "replacement node proof"
    And I remember the speaking address as "replacement node"
    Then speaking addresses "initial node" and "replacement node" should have different "nodeid,chatid"
    When I visit the remembered speaking address "initial node"
    Then the speaking history should contain "original permanent node proof" once
    And speaking "Redo" should be unavailable
    And speaking "Done" should be unavailable
    And speaking "Send" should be unavailable

  Scenario: S19 Speaking acceptance remains independent of manual review
    Given SmoothLingua course "SPEECH" has teacher review "1" and peer review "1"
    And the SmoothLingua lesson "Introductions" tracks completion of all work
    And I am on the "Introductions" "smoothlingua activity" page logged in as "robin"
    And I open the player speaking chat for "intro"
    When I send the speaking text "ready with reviews enabled"
    And I press speaking "Done"
    Then the speaking status should show "Speaking work submitted."
    And I should see "Open" in the "[data-speaking-review] .smoothlingua-review-result > p:first-of-type" "css_element"
    And SmoothLingua review stage "Peer review" shows "Unavailable"
    And SmoothLingua review stage "Teacher review" shows "Pending"
    And "Confirm review" "button" should not exist in the "[data-speaking-chat]" "css_element"
    And "textarea[name='comment']" "css_element" should not exist in the "[data-speaking-chat]" "css_element"
    And I am on the "Introductions" "smoothlingua activity" page
    And the player speaking row for "intro" should show "Submitted"
    When I open the speaking list in course "SPEECH"
    Then the speaking list should omit "Introduce me"
    And "Common results" "link" should not exist
    When I select the speaking list tab "Chat history"
    And I open the speaking list chat for "Introduce me"
    Then the speaking history should contain "ready with reviews enabled" once
    And SmoothLingua review stage "Peer review" shows "Unavailable"
    And SmoothLingua review stage "Teacher review" shows "Pending"
    And "Confirm review" "button" should not exist in the "[data-speaking-chat]" "css_element"
    And "textarea[name='comment']" "css_element" should not exist in the "[data-speaking-chat]" "css_element"
    And speaking "Redo" should be available

  @javascript
  Scenario: S09 Loading older text joins the same local day and preserves forward updates
    Given the speaking test day is away from the local midnight
    And I am on the "Introductions" "smoothlingua activity" page logged in as "robin"
    And I open the player speaking chat for "intro"
    And I send speaking entries "1" to "52"
    And I remember the speaking address as "long history"
    And I remember the speaking tab as "long sender"
    And I visit the remembered speaking address "long history" in a new tab named "long reader"
    And I remember the speaking document
    Then the visible speaking range should be "3" to "52" with one day heading
    When I remember the reading anchor at "entry 03"
    And I load earlier speaking messages
    Then the visible speaking range should be "1" to "52" with one day heading
    And the speaking reading anchor should keep its position
    When I switch to the speaking tab "long sender"
    And I send the speaking text "entry 53"
    And I switch to the speaking tab "long reader"
    Then the speaking history should contain "entry 53" once
    And the visible speaking range should be "1" to "53" with one day heading
    And the speaking document should still be mounted
