@mod @mod_smoothlingua @mod_smoothlingua_meeting
Feature: SmoothLingua meetings follow the learner's activity and group access

  Background:
    Given the following "courses" exist:
      | shortname | fullname       |
      | K         | Meeting course |
    And the following "users" exist:
      | username | firstname | lastname | timezone |
      | anna     | Anna      | Finch    | UTC      |
      | boris    | Boris     | Finch    | UTC      |
      | vera     | Vera      | Finch    | UTC      |
      | outsider | Kit       | Finch    | UTC      |
      | teacher  | Taylor    | Finch    | UTC      |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | anna     | K      | student        |
      | boris    | K      | student        |
      | vera     | K      | student        |
      | outsider | K      | student        |
      | teacher  | K      | editingteacher |
    And the following "groups" exist:
      | idnumber | name | course |
      | p        | Pair Alder | K      |
      | t        | Trio | K      |
    And the following "group members" exist:
      | user  | group |
      | anna  | p     |
      | boris | p     |
      | anna  | t     |
      | boris | t     |
      | vera  | t     |

  @javascript
  Scenario: A01 The task menu and an empty or submitted joint chat open the same meeting
    Given the following SmoothLingua lesson "Interview workshop" is published in "K":
      | id   | parent | type     | title         | page |
      | s1   |        | speaking | Pair practice | talk |
      | solo |        | speaking | Personal talk | talk |
    And the SmoothLingua lesson "Interview workshop" has group mode "Visible groups"
    And I log in as "teacher"
    And I open the SmoothLingua "speech" assignments page for "K"
    And I set the field "Select Pair practice" to "1"
    And I preview SmoothLingua "Replace groups" in "Pair" mode for "Pair Alder"
    And I press "Apply changes"
    And I log out
    And I am on the "Interview workshop" "smoothlingua activity" page logged in as "anna"
    Then player card "solo" should offer no meeting planning
    When I open the player speaking chat for "solo"
    Then the speaking page should show "Personal talk" as an empty personal chat
    And "Plan meeting" "link" should not exist
    When I return to the speaking player tab
    And I open the player speaking chat for "s1"
    Then the speaking page should show "Pair practice" as an empty joint chat
    And speaking "Done" should be unavailable
    When I remember the speaking address as "empty-pair-chat"
    And I click on "Plan meeting" "link"
    And I remember the meeting address as "from-chat"
    And I return to the speaking player tab
    And I open the meeting planner from player card "s1"
    And I remember the meeting address as "from-card"
    Then the meeting addresses "from-card" and "from-chat" should have identical "courseid,cmid,nodeid,assignmentid"
    And the meeting address "from-chat" should have no "chatid" parameter
    When I fill the meeting interval 7 days from today at "12:00" for 45 minutes
    And I press "Propose a time"
    And I remember the meeting address as "pair-meeting"
    Then I should see "Awaiting confirmation" in the "[data-meeting-current]" "css_element"
    And current time votes should be accepted by "Anna Finch" and pending for "Boris Finch"
    When I visit the remembered speaking address "empty-pair-chat"
    And I click on "Plan meeting" "link"
    Then the meeting address should match "pair-meeting"
    When I visit the remembered speaking address "empty-pair-chat"
    Then the speaking page should show "Pair practice" as an empty joint chat
    And speaking "Done" should be unavailable
    And speaking "Redo" should be unavailable
    When I send the speaking text "Anna submits her speaking work"
    And I press speaking "Done"
    Then speaking "Redo" should be available
    When I click on "Plan meeting" "link"
    Then the meeting address should match "pair-meeting"

  @javascript
  Scenario: A02 A branch-specific meeting is accessible from the other role without disclosing its task
    Given the following SmoothLingua lesson "Route workshop" is published in "K":
      | id         | parent | type     | title                | page |
      | routes     |        | variants | Local routes         | talk |
      | north      | routes | variant  | North                | talk |
      | north-talk | north  | speaking | North harbour prompt | talk |
      | south      | routes | variant  | South                | talk |
      | south-talk | south  | speaking | South bridge prompt  | talk |
    And the SmoothLingua lesson "Route workshop" has group mode "Visible groups"
    And I log in as "teacher"
    And I open the SmoothLingua "speech" assignments page for "K"
    And I set the field "Select Local routes" to "1"
    And I preview SmoothLingua "Replace groups" in "Pair" mode for "Pair Alder"
    And I press "Apply changes"
    And I log out
    And I am on the "Route workshop" "smoothlingua activity" page logged in as "anna"
    When I open the meeting planner from player card "routes"
    And I remember the meeting address as "block"
    Then "Propose a time" "button" should exist
    When I am on the "Route workshop" "smoothlingua activity" page
    And I choose the SmoothLingua composition "Pair Alder"
    And I remember the rendered speaking branch for meetings as "annas-branch"
    And I open the only rendered player speaking chat for meeting setup
    And I send the speaking text "Both partners can read this conversation"
    And I return to the player tab from the meeting setup chat
    And I open the meeting planner from remembered speaking branch "annas-branch"
    And I remember the meeting address as "nested"
    Then the meeting addresses "block" and "nested" should have identical "courseid,cmid,assignmentid"
    And the meeting addresses "block" and "nested" should have different "nodeid"
    When I fill the meeting interval 7 days from today at "12:00" for 45 minutes
    And I press "Propose a time"
    And I remember the meeting address as "nested-meeting"
    And I remember the teaching link for meeting branch "annas-branch" as "annas-activity"
    And I log out
    And I am on the "Route workshop" "smoothlingua activity" page logged in as "boris"
    And I choose the SmoothLingua composition "Pair Alder"
    And I remember the rendered speaking branch for meetings as "boriss-branch"
    Then meeting branches "annas-branch" and "boriss-branch" should be different
    When I open My meetings in course "K"
    And I open meeting row "nested-meeting"
    Then the meeting page should omit the title of branch "annas-branch"
    And the meeting markup should omit the remembered URL "annas-activity"
    When I click on "Open chat" "link"
    Then the speaking history should contain "Both partners can read this conversation" once
    When I visit the remembered meeting address "nested-meeting"
    And I confirm the meeting action "Accept time"
    Then I should see "Confirmed" in the "[data-meeting-current]" "css_element"
    And the meeting page should omit the title of branch "annas-branch"
    And the meeting markup should omit the remembered URL "annas-activity"
    When I visit the remembered meeting address "block"
    Then "Propose a time" "button" should exist
    When I fill the meeting interval 8 days from today at "14:00" for 30 minutes
    And I press "Propose a time"
    And I remember the meeting address as "block-meeting"
    Then the meeting addresses "block-meeting" and "nested-meeting" should have different "meetingid"

  @javascript
  Scenario: A03 A teacher in the composition can plan and read history only in the switched student role
    Given the following "role capabilities" exist:
      | role           | mod/smoothlingua:submit |
      | editingteacher | allow                  |
    And the following "groups" exist:
      | idnumber | name          | course |
      | pteach   | Teaching pair | K      |
    And the following "group members" exist:
      | user    | group  |
      | anna    | pteach |
      | teacher | pteach |
    And the following SmoothLingua lesson "Teacher role workshop" is published in "K":
      | id | parent | type     | title               | page |
      | st |        | speaking | Private role prompt | talk |
    And the SmoothLingua lesson "Teacher role workshop" has group mode "Visible groups"
    And I log in as "teacher"
    And I open the SmoothLingua "speech" assignments page for "K"
    And I set the field "Select Private role prompt" to "1"
    And I preview SmoothLingua "Replace groups" in "Pair" mode for "Teaching pair"
    And I press "Apply changes"
    And I log out
    And I am on the "Teacher role workshop" "smoothlingua activity" page logged in as "anna"
    And I open the meeting planner from player card "st"
    And I remember the meeting address as "teacher-planner"
    And I fill the meeting interval 7 days from today at "12:00" for 45 minutes
    And I press "Propose a time"
    And I remember the meeting address as "teacher-meeting"
    And I log out
    When I am on the "Teacher role workshop" "smoothlingua activity" page logged in as "teacher"
    Then player card "st" should offer no meeting planning
    And the meeting address "teacher-planner" should show denial "This meeting or planning action is unavailable."
    When I am on the "Teacher role workshop" "smoothlingua activity" page
    And I follow "Switch role to..." in the user menu
    And I press "Student"
    And I am on the "Teacher role workshop" "smoothlingua activity" page
    And I open the meeting planner from player card "st"
    Then the meeting address should match "teacher-meeting"
    When I confirm the meeting action "Accept time"
    And I move the meeting start at "teacher-meeting" into the past before reconciliation
    And I open My meetings in course "K"
    And I click on "History" "link"
    And I open meeting row "teacher-meeting"
    Then I should see "Confirmed" in the "[data-meeting-current]" "css_element"
    When I am on the "Teacher role workshop" "smoothlingua activity" page
    And I follow "Return to my normal role" in the user menu
    Then the meeting address "teacher-meeting" should show denial "This meeting or planning action is unavailable." without revealing "Anna Finch|12:00|Private role prompt"

  Scenario: A04 Common results expose a read-only chat and conceal meeting data
    Given the following SmoothLingua lesson "Shared results workshop" is published in "K":
      | id | parent | type     | title              | page |
      | s1 |        | speaking | Private pair topic | talk |
    And the SmoothLingua lesson "Shared results workshop" has group mode "Visible groups"
    And I log in as "teacher"
    And I open the SmoothLingua "speech" assignments page for "K"
    And I set the field "Select Private pair topic" to "1"
    And I preview SmoothLingua "Replace groups" in "Pair" mode for "Pair Alder"
    And I press "Apply changes"
    And I open the speaking list in course "K"
    And I press "Enable common results"
    And I log out
    And I am on the "Shared results workshop" "smoothlingua activity" page logged in as "anna"
    And I open the meeting planner from player card "s1"
    And I fill the meeting interval 7 days from today at "12:00" for 45 minutes
    And I press "Propose a time"
    And I remember the meeting address as "private-meeting"
    And I am on the "Shared results workshop" "smoothlingua activity" page
    And I open the player speaking chat for "s1"
    And I send the speaking text "Published pair text"
    And I press speaking "Done"
    And I remember the speaking address as "published-chat"
    And I log out
    And I log in as "boris"
    And I visit the remembered speaking address "published-chat"
    And I send the speaking text "Published partner reply"
    And I press speaking "Done"
    And I log out
    When I log in as "outsider"
    And I open the speaking list in course "K"
    And I select the speaking list tab "Common results"
    And I open the speaking list chat for "Private pair topic" in "Pair Alder"
    Then the speaking history should contain "Published pair text" once
    And the speaking chat should be read-only
    And "Plan meeting" "link" should not exist
    When I open My meetings in course "K"
    Then I should see "No meetings are available in this section."
    And the meeting page should omit the address "private-meeting"
    And the denial for meeting address "private-meeting" should also cover a missing meeting without revealing "Anna Finch|Boris Finch|12:00|Private pair topic"
    When I log out
    And I visit the remembered meeting address "private-meeting"
    Then "Log in" "button" should exist

  Scenario Outline: <id> Effective no-groups mode leaves only individual speaking
    Given the following SmoothLingua lesson "Mode workshop" is published in "K":
      | id         | parent | type     | title          | page |
      | s1         |        | speaking | Pair practice  | talk |
      | routes     |        | variants | Local routes   | talk |
      | north      | routes | variant  | North          | talk |
      | north-talk | north  | speaking | North practice | talk |
      | south      | routes | variant  | South          | talk |
      | south-talk | south  | speaking | South practice | talk |
      | west       | routes | variant  | West           | talk |
      | west-talk  | west   | speaking | West practice  | talk |
    And the SmoothLingua lesson "Mode workshop" has group mode "Visible groups"
    And I log in as "teacher"
    And I open the SmoothLingua "speech" assignments page for "K"
    And I set the field "Select <target>" to "1"
    And I preview SmoothLingua "Replace groups" in "<mode>" mode for "<group>"
    And I press "Apply changes"
    And I log out
    And I am on the "Mode workshop" "smoothlingua activity" page logged in as "anna"
    And I open the meeting planner from player card "<card>"
    And I remember the meeting address as "old-planner"
    And I fill the meeting interval 7 days from today at "12:00" for 45 minutes
    And I press "Propose a time"
    And I remember the meeting address as "old-meeting"
    And I am on the "Mode workshop" "smoothlingua activity" page
    And I choose the assigned meeting branch "<group>" if displayed
    And I open the setup speaking chat under meeting card "<card>"
    And I send the speaking text "Original joint chat text"
    And I remember the speaking address as "old-joint-chat"
    And I log out
    And the meeting fixture learners "<voters>" confirm the time at "old-meeting"
    And I log in as "anna"
    And I open the Moodle calendar day 7 days from today
    Then the calendar day should show 1 SmoothLingua meeting events
    When no groups are effective for "Mode workshop" in course "K" through "<setting>"
    And I am on the "Mode workshop" "smoothlingua activity" page
    And I choose personal branch "North" for meeting card "<card>" if it has variants
    Then player card "<card>" should offer no meeting planning
    And player card "<personal>" should offer no meeting planning
    When I open the player speaking chat for "<personal>"
    Then the speaking page should show "<title>" as an empty personal chat
    And "Plan meeting" "link" should not exist
    When I send the speaking text "Anna's individual proof"
    And I remember the speaking address as "annas-personal"
    And I visit the remembered speaking address "old-joint-chat"
    Then the speaking history should contain "Original joint chat text" once
    And the speaking chat should be read-only
    And "Plan meeting" "link" should not exist
    When I visit the remembered meeting address "old-planner"
    Then "Propose a time" "button" should not exist
    And the meeting response should expose no form or teaching link
    And the meeting address "old-meeting" should show denial "This meeting or planning action is unavailable."
    When I run all adhoc tasks
    And I run the scheduled task "\mod_smoothlingua\task\sweep_meetings"
    And I open the Moodle calendar day 7 days from today
    Then the calendar day should show 0 SmoothLingua meeting events
    When I log out
    And I am on the "Mode workshop" "smoothlingua activity" page logged in as "boris"
    And I choose personal branch "North" for meeting card "<card>" if it has variants
    And I open the player speaking chat for "<personal>"
    Then the speaking page should show "<title>" as an empty personal chat
    And "Plan meeting" "link" should not exist
    When I send the speaking text "Boris's individual proof"
    And I remember the speaking address as "boriss-personal"
    Then speaking addresses "annas-personal" and "boriss-personal" should have different "chatid"
    And the speaking history should omit "Anna's individual proof"

    Examples: Activity mode in the HTML driver
      | id  | setting  | target        | mode | group | voters | card | personal | title         |
      | A05 | activity | Pair practice | Pair | Pair Alder | boris  | s1   | s1       | Pair practice |

    @javascript
    Examples: Forced course mode with a managed branch
      | id  | setting | target       | mode  | group | voters     | card   | personal   | title          |
      | A06 | course  | Local routes | Group | Trio  | boris,vera | routes | north-talk | North practice |

  @javascript
  Scenario: A07 Same-name groups stay distinguishable in the chooser, chats, and course list
    Given the following "courses" exist:
      | shortname | fullname              |
      | K2        | Other meeting course  |
    And the following "course enrolments" exist:
      | user    | course | role           |
      | anna    | K2     | student        |
      | boris   | K2     | student        |
      | teacher | K2     | editingteacher |
    And the following "groups" exist:
      | idnumber | name       | course |
      | p2       | Second pair | K      |
      | other    | Other pair  | K2     |
    And the following "group members" exist:
      | user  | group |
      | anna  | p2    |
      | boris | p2    |
      | anna  | other |
      | boris | other |
    And the following SmoothLingua lesson "Composition workshop" is published in "K":
      | id | parent | type     | title             | page |
      | s1 |        | speaking | Speaking practice | talk |
    And the following SmoothLingua lesson "Other workshop" is published in "K2":
      | id | parent | type     | title                 | page |
      | s1 |        | speaking | Other course practice | talk |
    And the SmoothLingua lesson "Composition workshop" has group mode "Visible groups"
    And the SmoothLingua lesson "Other workshop" has group mode "Visible groups"
    And I log in as "teacher"
    And I open the SmoothLingua "speech" assignments page for "K"
    And I set the field "Select Speaking practice" to "1"
    And I preview SmoothLingua "Replace groups" in "Pair" mode for "Pair Alder,Second pair"
    And I press "Apply changes"
    And I open the SmoothLingua "speech" assignments page for "K2"
    And I set the field "Select Other course practice" to "1"
    And I preview SmoothLingua "Replace groups" in "Pair" mode for "Other pair"
    And I press "Apply changes"
    And I log out
    And I am on the "Other workshop" "smoothlingua activity" page logged in as "anna"
    And I open the meeting planner from player card "s1"
    And I fill the meeting interval 7 days from today at "12:00" for 45 minutes
    And I press "Propose a time"
    And I remember the meeting address as "other-course"
    And I am on the "Composition workshop" "smoothlingua activity" page
    And I open the player speaking chat for "s1" in "Pair Alder"
    And I send the speaking text "First composition only"
    And I remember the speaking address as "first-chat"
    And I return to the speaking player tab
    And I open the player speaking chat for "s1" in "Second pair"
    And I send the speaking text "Second composition only"
    And I remember the speaking address as "second-chat"
    And meeting groups "p" and "p2" in "K" are both named "Twin pair"
    When I am on the "Composition workshop" "smoothlingua activity" page
    And I open the meeting planner from player card "s1"
    And I remember the meeting address as "chooser"
    Then I should see "Choose a group"
    And the meeting address "chooser" should have no "assignmentid" parameter
    And the meeting chooser should show distinct links for groups "p" and "p2" in "K"
    When I choose meeting group "p" in "K"
    And I fill the meeting interval 7 days from today at "12:00" for 45 minutes
    And I press "Propose a time"
    And I remember the meeting address as "first-meeting"
    And I visit the remembered speaking address "first-chat"
    Then the speaking history should contain "First composition only" once
    And the speaking history should omit "Second composition only"
    When I remember the meeting link "Plan meeting" as "first-chat-planner"
    And I click on "Plan meeting" "link"
    Then the meeting address should match "first-meeting"
    When I visit the remembered speaking address "second-chat"
    Then the speaking history should contain "Second composition only" once
    And the speaking history should omit "First composition only"
    When I click on "Plan meeting" "link"
    And I remember the meeting address as "second-chat-planner"
    Then the meeting addresses "first-chat-planner" and "second-chat-planner" should have different "assignmentid"
    And the meeting candidates should omit "first-meeting"
    When I visit the remembered meeting address "chooser"
    And I choose meeting group "p2" in "K"
    Then the meeting address should match "second-chat-planner"
    When I fill the meeting interval 8 days from today at "14:00" for 30 minutes
    And I press "Propose a time"
    And I remember the meeting address as "second-meeting"
    Then the meeting addresses "first-meeting" and "second-meeting" should have different "meetingid"
    When I open My meetings in course "K"
    Then the meeting page should include the address "first-meeting"
    And the meeting page should include the address "second-meeting"
    And the meeting page should omit the address "other-course"
    And I should not see "Other workshop"
