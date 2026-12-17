@mod @mod_smoothlingua @mod_smoothlingua_assignments
Feature: Preview and apply changes to SmoothLingua targets
  Background:
    Given the following "courses" exist:
      | shortname | fullname            | format | enablecompletion |
      | BULK      | Assignment workshop | topics | 1                |
    And the following "users" exist:
      | username | firstname | lastname |
      | teacher  | Taylor    | Teacher  |
      | robin    | Robin     | Learner  |
      | wren     | Wren      | Learner  |
      | jay      | Jay       | Learner  |
      | lee      | Lee       | Learner  |
    And the following "course enrolments" exist:
      | user    | course | role           |
      | teacher | BULK   | editingteacher |
      | robin   | BULK   | student        |
      | wren    | BULK   | student        |
      | jay     | BULK   | student        |
      | lee     | BULK   | student        |
    And the following "groups" exist:
      | idnumber | name         | course |
      | pair-a   | Pair Alder   | BULK   |
      | pair-b   | Pair Birch   | BULK   |
      | pair-c   | Pair Cedar   | BULK   |
      | trio     | Trio Elm     | BULK   |
      | quartet  | Quartet Pine | BULK   |
    And the following "group members" exist:
      | user  | group   |
      | robin | pair-a  |
      | wren  | pair-a  |
      | robin | pair-b  |
      | jay   | pair-b  |
      | robin | pair-c  |
      | lee   | pair-c  |
      | robin | trio    |
      | wren  | trio    |
      | jay   | trio    |
      | robin | quartet |
      | wren  | quartet |
      | jay   | quartet |
      | lee   | quartet |

  @b1
  Scenario: A common command previews compatibility for each selected block and can be cancelled
    Given the following SmoothLingua lesson "Branch workshop" is published in "BULK":
      | id     | parent | type     | title             |
      | three  |        | variants | Three routes      |
      | north  | three  | variant  | North route       |
      | talk   | north  | speaking | Nested interview  |
      | east   | three  | variant  | East route        |
      | west   | three  | variant  | West route        |
      | four   |        | variants | Four trails       |
      | ridge  | four   | variant  | Ridge trail       |
      | valley | four   | variant  | Valley trail      |
      | lake   | four   | variant  | Lake trail        |
      | shore  | four   | variant  | Shore trail       |
      | intro  |        | speaking | Solo introduction |
    And the SmoothLingua lesson "Branch workshop" has group mode "Visible groups"
    And I log in as "teacher"
    And I open the SmoothLingua "speech" assignments page for "BULK"
    Then I should see "Nested interview" in the "#smoothlingua-assignment-targets" "css_element"
    And "Select Nested interview" "checkbox" should not exist
    When I set the field "Select Three routes" to "1"
    And I set the field "Select Four trails" to "1"
    And I preview SmoothLingua "Replace groups" in "Group" mode for "Pair Alder, Trio Elm, Quartet Pine"
    Then the following should exist in the "smoothlingua-assignment-preview" table:
      | Target       | Groups to add | Rejected groups              |
      | Three routes | Trio Elm      | Pair Alder                   |
      | Three routes | Trio Elm      | Quartet Pine                 |
      | Three routes | Trio Elm      | match the number of branches |
      | Four trails  | Quartet Pine  | Pair Alder                   |
      | Four trails  | Quartet Pine  | Trio Elm                     |
    When I follow "Back to assignment list"
    Then the following should exist in the "smoothlingua-assignment-targets" table:
      | Target       | Assignment state      | Groups |
      | Three routes | Individual by default | None   |
      | Four trails  | Individual by default | None   |
    When I set the field "Select Three routes" to "1"
    And I set the field "Select Four trails" to "1"
    And I preview SmoothLingua "Replace groups" in "Group" mode for "Pair Alder, Trio Elm, Quartet Pine"
    And I press "Apply changes"
    Then the following should exist in the "smoothlingua-assignment-results" table:
      | Target       | Result |
      | Three routes | Saved  |
      | Four trails  | Saved  |
    And the following should exist in the "smoothlingua-assignment-targets" table:
      | Target            | Mode       | Assignment state      | Groups       |
      | Three routes      | Group      | Assigned              | Trio Elm     |
      | Four trails       | Group      | Assigned              | Quartet Pine |
      | Solo introduction | Individual | Individual by default | None         |

  @b2
  Scenario: Add, remove and replace groups on selected speaking tasks without JavaScript
    Given the following SmoothLingua lesson "Discussion workshop" is published in "BULK":
      | id     | parent | type     | title             |
      | greet  |        | speaking | Greeting practice |
      | recall |        | speaking | Recall practice   |
    And the SmoothLingua lesson "Discussion workshop" has group mode "Visible groups"
    And I log in as "teacher"
    And I open the SmoothLingua "speech" assignments page for "BULK"
    And I set the field "Select Greeting practice" to "1"
    And I set the field "Select Recall practice" to "1"
    When I preview SmoothLingua "Add groups" in "Pair" mode for "Pair Alder"
    Then the following should exist in the "smoothlingua-assignment-preview" table:
      | Target            | Groups to add | Groups to keep | Groups to remove |
      | Greeting practice | Pair Alder    | None           | None             |
      | Recall practice   | Pair Alder    | None           | None             |
    When I remember the SmoothLingua form for button "Apply changes"
    And I press "Apply changes"
    And I open the SmoothLingua "speech" assignments page for "BULK"
    Then the following should exist in the "smoothlingua-assignment-targets" table:
      | Target            | Groups     |
      | Greeting practice | Pair Alder |
      | Recall practice   | Pair Alder |
    When I resend the remembered SmoothLingua form and keep the role and pass of "greet" in "Discussion workshop" for "robin"
    Then the following should exist in the "smoothlingua-assignment-results" table:
      | Target            | Result    |
      | Greeting practice | Unchanged |
      | Recall practice   | Unchanged |
    When I set the field "Select Greeting practice" to "1"
    And I set the field "Select Recall practice" to "1"
    And I preview SmoothLingua "Add groups" in "Pair" mode for "Pair Birch"
    Then the following should exist in the "smoothlingua-assignment-preview" table:
      | Target            | Groups to add | Groups to keep | Groups to remove |
      | Greeting practice | Pair Birch    | Pair Alder     | None             |
      | Recall practice   | Pair Birch    | Pair Alder     | None             |
    When I press "Apply changes"
    Then the following should exist in the "smoothlingua-assignment-targets" table:
      | Target            | Groups     |
      | Greeting practice | Pair Alder |
      | Greeting practice | Pair Birch |
      | Recall practice   | Pair Alder |
      | Recall practice   | Pair Birch |
    When I set the field "Select Greeting practice" to "1"
    And I set the field "Select Recall practice" to "1"
    And I preview SmoothLingua "Remove groups" in "Pair" mode for "Pair Alder"
    Then the following should exist in the "smoothlingua-assignment-preview" table:
      | Target            | Groups to add | Groups to keep | Groups to remove |
      | Greeting practice | None          | Pair Birch     | Pair Alder       |
      | Recall practice   | None          | Pair Birch     | Pair Alder       |
    When I press "Apply changes"
    Then the following should exist in the "smoothlingua-assignment-targets" table:
      | Target            | Groups     |
      | Greeting practice | Pair Birch |
      | Recall practice   | Pair Birch |
    And I should not see "Pair Alder" in the "#smoothlingua-assignment-targets" "css_element"
    When I set the field "Select Greeting practice" to "1"
    And I set the field "Select Recall practice" to "1"
    And I preview SmoothLingua "Replace groups" in "Pair" mode for "Pair Cedar"
    Then the following should exist in the "smoothlingua-assignment-preview" table:
      | Target            | Groups to add | Groups to keep | Groups to remove |
      | Greeting practice | Pair Cedar    | None           | Pair Birch       |
      | Recall practice   | Pair Cedar    | None           | Pair Birch       |
    When I press "Apply changes"
    Then the following should exist in the "smoothlingua-assignment-targets" table:
      | Target            | Groups     |
      | Greeting practice | Pair Cedar |
      | Recall practice   | Pair Cedar |
    And I should not see "Pair Birch" in the "#smoothlingua-assignment-targets" "css_element"
    When I set the field "Select Greeting practice" to "1"
    And I preview SmoothLingua "Set individual mode" in "Individual" mode for ""
    Then the following should exist in the "smoothlingua-assignment-preview" table:
      | Target            | Mode       | Groups to remove |
      | Greeting practice | Individual | Pair Cedar       |
    When I press "Apply changes"
    And I open the SmoothLingua "speech" assignments page for "BULK"
    Then the following should exist in the "smoothlingua-assignment-targets" table:
      | Target            | Assignment state     | Groups     |
      | Greeting practice | Individual by choice | None       |
      | Recall practice   | Assigned             | Pair Cedar |

  @b3
  Scenario: Waiting for groups must be accepted for each target, including after removing the last group
    Given the following config values are set as admin:
      | enablecompletion | 1 |
    And the following SmoothLingua lesson "Waiting workshop" is published in "BULK":
      | id      | parent | type     | title              |
      | wait    |        | variants | Waiting routes     |
      | common  | wait   | text     | Shared route notes |
      | wfirst  | wait   | variant  | First route        |
      | wsecond | wait   | variant  | Second route       |
      | wthird  | wait   | variant  | Third route        |
      | keep    |        | variants | Unchanged routes   |
      | kfirst  | keep   | variant  | First choice       |
      | ksecond | keep   | variant  | Second choice      |
      | kthird  | keep   | variant  | Third choice       |
    And the SmoothLingua lesson "Waiting workshop" has group mode "Visible groups"
    And the SmoothLingua lesson "Waiting workshop" tracks completion of all work
    And I log in as "teacher"
    And I open the SmoothLingua "speech" assignments page for "BULK"
    And I set the field "Select Waiting routes" to "1"
    And I set the field "Select Unchanged routes" to "1"
    When I preview SmoothLingua "Replace groups" in "Group" mode for "Quartet Pine"
    Then "Apply changes" "button" should not exist
    And "Leave Unchanged routes waiting for a group" "checkbox" should exist
    When I set the field "Leave Waiting routes waiting for a group" to "1"
    And I press "Review waiting choices"
    And I press "Apply changes"
    Then the following should exist in the "smoothlingua-assignment-targets" table:
      | Target           | Assignment state      |
      | Waiting routes   | Waiting for a group   |
      | Unchanged routes | Individual by default |
    And the following should exist in the "smoothlingua-assignment-results" table:
      | Target           | Result  |
      | Waiting routes   | Saved   |
      | Unchanged routes | Skipped |
    When I log out
    And I am on the "Waiting workshop" "smoothlingua activity" page logged in as "robin"
    Then I should see "You are waiting for a variant assignment."
    And I should see "Shared route notes"
    And "First route" "link" should not exist
    And the "Complete all required tasks" completion condition of "Waiting workshop" is displayed as "todo"
    When I log out
    And I log in as "teacher"
    And I open the SmoothLingua "speech" assignments page for "BULK"
    And I set the field "Select Waiting routes" to "1"
    And I preview SmoothLingua "Add groups" in "Group" mode for "Trio Elm"
    And I press "Apply changes"
    And I set the field "Select Waiting routes" to "1"
    And I preview SmoothLingua "Remove groups" in "Group" mode for "Trio Elm"
    Then "Apply changes" "button" should not exist
    And I should see "Trio Elm" in the "#smoothlingua-assignment-preview" "css_element"
    When I set the field "Leave Waiting routes waiting for a group" to "1"
    And I press "Review waiting choices"
    And I press "Apply changes"
    Then the following should exist in the "smoothlingua-assignment-targets" table:
      | Target         | Assignment state    | Groups |
      | Waiting routes | Waiting for a group | None   |

  @b4 @javascript
  Scenario: Mixed bulk selection skips a no-groups activity and leaves peer pairs available
    Given the following SmoothLingua lesson "Open choice lesson" is published in "BULK":
      | id     | parent | type     | title           |
      | open   |        | variants | Open routes     |
      | amber  | open   | variant  | Amber route     |
      | warm   | amber  | text     | Amber material  |
      | violet | open   | variant  | Violet route    |
      | cold   | violet | text     | Violet material |
    And the following SmoothLingua lesson "Joint choice lesson" is published in "BULK":
      | id    | parent | type     | title        |
      | joint |        | variants | Joint routes |
      | ridge | joint  | variant  | Ridge route  |
      | river | joint  | variant  | River route  |
    And the SmoothLingua lesson "Open choice lesson" has group mode "No groups"
    And the SmoothLingua lesson "Joint choice lesson" has group mode "Visible groups"
    And I log in as "teacher"
    And I open the SmoothLingua "speech" assignments page for "BULK"
    And I set the field "assignment-filter-lessonid" to "Open choice lesson"
    And I press "Filter"
    Then I should see "Available modes: Individual" in the "#smoothlingua-assignment-targets" "css_element"
    And I should see "Joint assignments are available when the Moodle group mode is Separate groups or Visible groups."
    And "Swap roles" "checkbox" should not exist
    And "Pair Alder" "checkbox" should not exist
    When I follow "Reset filters"
    And I set the field "Select Open routes" to "1"
    And I set the field "Select Joint routes" to "1"
    And I preview SmoothLingua "Replace groups" in "Pair" mode for "Pair Alder"
    Then the following should exist in the "smoothlingua-assignment-preview" table:
      | Target       | Assignment state                    |
      | Open routes  | The Moodle group mode is No groups. |
      | Joint routes | Ready to apply                      |
    And "Leave Open routes waiting for a group" "checkbox" should not exist
    When I press "Apply changes"
    Then the following should exist in the "smoothlingua-assignment-results" table:
      | Target       | Result  |
      | Open routes  | Skipped |
      | Joint routes | Saved   |
    When I open the SmoothLingua "peer" assignments page for "BULK"
    And I follow "Section: General"
    And I follow "Lesson: Open choice lesson"
    Then I should see "Pair Alder" in the "#smoothlingua-peer-candidates" "css_element"
    When I log out
    And I am on the "Open choice lesson" "smoothlingua activity" page logged in as "robin"
    Then "Amber route" "button" should exist
    And "Violet route" "button" should exist
    When I press "Violet route"
    Then I should see "Violet material"
    And I should not see "Amber material"

  @b5
  Scenario Outline: An outdated preview row cannot overwrite changes to a single activity
    Given the following SmoothLingua lesson "Changing lesson" is published in "BULK":
      | id     | parent | type     | title         |
      | change |        | variants | Changing path |
      | first  | change | variant  | First path    |
      | second | change | variant  | Second path   |
    And the following SmoothLingua lesson "Steady lesson" is published in "BULK":
      | id     | parent | type     | title       |
      | steady |        | variants | Steady path |
      | west   | steady | variant  | West path   |
      | east   | steady | variant  | East path   |
    And the SmoothLingua lesson "Changing lesson" has group mode "Visible groups"
    And the SmoothLingua lesson "Steady lesson" has group mode "Visible groups"
    And I log in as "teacher"
    And I open the SmoothLingua "speech" assignments page for "BULK"
    And I set the field "assignment-filter-state" to "Individual by default"
    And I press "Filter"
    And I set the field "Select Changing path" to "1"
    And I set the field "Select Steady path" to "1"
    And I remember the SmoothLingua bulk target "Steady path"
    And I preview SmoothLingua "Add groups" in "Pair" mode for "Pair Alder"
    And I remember the SmoothLingua form for button "Apply changes"
    And the previewed SmoothLingua lesson "Changing lesson" has "<mutation>" in "BULK":
      | id     | parent | type     | title         |
      | change |        | variants | Changing path |
      | first  | change | variant  | First path    |
      | fresh  | change | variant  | Fresh path    |
    When I press "Apply changes"
    Then the following should exist in the "smoothlingua-assignment-results" table:
      | Target        | Result           |
      | Changing path | Settings changed |
    And the remembered SmoothLingua bulk target should show result "Saved"
    And I should not see "Steady path" in the "#smoothlingua-assignment-targets" "css_element"
    When I set the field "Select Changing path" to "1"
    And I preview SmoothLingua "Set individual mode" in "Individual" mode for ""
    And I press "Apply changes"
    And I resend the remembered SmoothLingua form
    And I follow "Reset filters"
    Then the following should exist in the "smoothlingua-assignment-targets" table:
      | Target        | Assignment state     | Groups     |
      | Changing path | Individual by choice | None       |
      | Steady path   | Assigned             | Pair Alder |

    Examples:
      | mutation     |
      | No groups    |
      | new branches |

  @b6 @javascript
  Scenario: Stable IDs preserve a joint submission across publication and changed IDs require reassignment
    Given the following SmoothLingua lesson "Revision workshop" is published in "BULK":
      | id      | parent  | type     | title                | answer |
      | stable  |         | variants | Stable routes        |        |
      | sfirst  | stable  | variant  | North trail          |        |
      | nr      | sfirst  | task     | Route record         |        |
      | nq      | nr      | question | Enter the route code | red    |
      | ssecond | stable  | variant  | South trail          |        |
      | sr      | ssecond | task     | Route record         |        |
      | sq      | sr      | question | Enter the route code | red    |
      | replace |         | variants | Changing routes      |        |
      | rfirst  | replace | variant  | First trail          |        |
      | rsecond | replace | variant  | Second trail         |        |
      | remove  |         | variants | Removed routes       |        |
      | xfirst  | remove  | variant  | First crossing       |        |
      | xsecond | remove  | variant  | Second crossing      |        |
    And the SmoothLingua lesson "Revision workshop" has group mode "Visible groups"
    And I log in as "teacher"
    And I open the SmoothLingua "speech" assignments page for "BULK"
    And I set the field "Select Stable routes" to "1"
    And I set the field "Select Changing routes" to "1"
    And I set the field "Select Removed routes" to "1"
    And I preview SmoothLingua "Add groups" in "Pair" mode for "Pair Alder"
    And I press "Apply changes"
    And I log out
    And I am on the "Revision workshop" "smoothlingua activity" page logged in as "robin"
    And I click on "Pair Alder" "link" in the "//*[@data-sl-title][normalize-space(.)='Stable routes'][@id=concat(ancestor::*[@data-sl-variant][1]/@id,'-title')]/ancestor::*[@data-sl-variant-content][1]/*[@data-sl-assignment-row]" "xpath_element"
    And I submit "red" in SmoothLingua branch work "1"
    And I reload the page
    And I remember the SmoothLingua work history link for "Pair Alder · Pass 1"
    And I remember the learner role and pass in SmoothLingua block "Stable routes"
    When the following SmoothLingua lesson "Revision workshop" is published in "BULK":
      | id      | parent  | type     | title                 | answer |
      | replace |         | variants | Changing routes       |        |
      | rfirst  | replace | variant  | First trail           |        |
      | rsecond | replace | variant  | Second trail          |        |
      | stable  |         | variants | Stable routes renamed |        |
      | ssecond | stable  | variant  | South trail renamed   |        |
      | sr      | ssecond | task     | Updated route record  |        |
      | sq      | sr      | question | Enter the route code  | red    |
      | sfirst  | stable  | variant  | North trail renamed   |        |
      | nr      | sfirst  | task     | Updated route record  |        |
      | nq      | nr      | question | Enter the route code  | red    |
      | remove  |         | variants | Removed routes        |        |
      | xfirst  | remove  | variant  | First crossing        |        |
      | xsecond | remove  | variant  | Second crossing       |        |
    And I reload the page
    Then I should see "Updated route record"
    And SmoothLingua block "Stable routes renamed" should show the remembered learner role and pass
    And SmoothLingua branch work "1" should be read-only with value ""
    And "Redo" should be available in SmoothLingua branch work "1"
    And my remembered SmoothLingua work history should show "1 of 1 correct"
    When the following SmoothLingua lesson "Revision workshop" is published in "BULK":
      | id      | parent  | type     | title                 | answer |
      | replace |         | variants | Changing routes       |        |
      | rfirst  | replace | variant  | First trail           |        |
      | rnew    | replace | variant  | New trail             |        |
      | stable  |         | variants | Stable routes renamed |        |
      | ssecond | stable  | variant  | South trail renamed   |        |
      | sr      | ssecond | task     | Updated route record  |        |
      | sq      | sr      | question | Enter the route code  | red    |
      | sfirst  | stable  | variant  | North trail renamed   |        |
      | nr      | sfirst  | task     | Updated route record  |        |
      | nq      | nr      | question | Enter the route code  | red    |
      | fresh   |         | speaking | Fresh speaking task   |        |
    And the following SmoothLingua lesson "Late workshop" is published in "BULK":
      | id   | parent | type     | title            |
      | late |        | speaking | Late orientation |
    And I log out
    And I log in as "teacher"
    And I open the SmoothLingua "speech" assignments page for "BULK"
    Then the following should exist in the "smoothlingua-assignment-targets" table:
      | Target                | Assignment state                                          |
      | Changing routes       | The published branches have changed.                      |
      | Revision workshop     | The previous target is missing from the published lesson. |
      | Stable routes renamed | Assigned                                                  |
      | Fresh speaking task   | Individual by default                                     |
      | Late orientation      | Individual by default                                     |
    And "Select Removed routes" "checkbox" should not exist
    When I follow "Changing routes"
    Then I should see "Revision workshop"
    When I log out
    And I am on the "Revision workshop" "smoothlingua activity" page logged in as "robin"
    Then I should see "My accepted work"
    And my remembered SmoothLingua work history should show "red"
    And "a[href*='workhistory.php']" "css_element" should exist in the "section[aria-labelledby$='-history']" "css_element"
    When I click on "Pair Alder · Pass 1" "link" in the "section[aria-labelledby$='-history']" "css_element"
    Then I should see "1 of 1 correct"
    And I should see "Pair Alder · Role" in the "//*[@role='main']//p[contains(normalize-space(.),' · Pass 1')]" "xpath_element"
    And I should see "red" in the "[role='main'] li" "css_element"
