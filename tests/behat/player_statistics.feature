@mod_smoothlingua @mod_smoothlingua_statistics @javascript
Feature: SmoothLingua reports accepted lesson progress in the Moodle side panel

  Background:
    Given the following "courses" exist:
      | shortname | fullname      | format |
      | STATS     | Field studies | topics |
      | COPY      | Other studies | topics |
    And the following "users" exist:
      | username | firstname | lastname | lang | timezone |
      | robin    | Robin     | Reed     | en   | UTC      |
      | wren     | Wren      | Reed     | en   | UTC      |
      | teacher  | Morgan    | Moss     | en   | UTC      |
    And the following "course enrolments" exist:
      | user    | course | role           |
      | robin   | STATS  | student        |
      | robin   | COPY   | student        |
      | wren    | STATS  | student        |
      | teacher | STATS  | editingteacher |

  @sl_t01
  Scenario Outline: Pages contribute by accepted owner count and preserve a neighbouring draft
    Given the following SmoothLingua lesson "Weighted study" is published in "STATS":
      | page   | id          | parent   | type     | title                 | answer |
      | first  | seed        |          | task     | Initial identification|        |
      | first  | seed-input  | seed     | question | First sample          | cedar  |
      | second | stepped     |          | task     | Two-step record       |        |
      | second | step-one    | stepped  | step     | First observation     |        |
      | second | step-field  | step-one | question | First step sample     | cedar  |
      | second | step-two    | stepped  | step     | Second observation    |        |
      | second | step-left   | step-two | question | Second step sample    | cedar  |
      | second | step-right  | step-two | question | Third step sample     | cedar  |
      | second | threshold   |          | task     | Check one sample      |        |
      | second | sample      | threshold| question | Identify this sample  | cedar  |
      | second | final       |          | task     | Independent response  |        |
      | second | draft       | final    | question | Record what you saw   |        |
      | theory | guide       |          | text     | Field theory          |        |
      | theory | handout     |          | file     | Field reference       |        |
    And I log in as "robin"
    And I save my SmoothLingua profile navigation as "<mode>" through Moodle preferences
    When I am on the "Weighted study" "smoothlingua activity" page
    Then the current SmoothLingua statistics should contain exactly:
      | term            | value  |
      | Lesson progress | 0%     |
      | Completed pages | 0 of 2 |
    And the SmoothLingua statistics should appear only in the Moodle side panel
    When I open SmoothLingua work "seed"
    And I enter "cedar" in input "1" of SmoothLingua node "seed-input"
    And I activate "Done" in SmoothLingua work "seed"
    Then I remember the last accepted SmoothLingua time for "seed" in "Weighted study" by "robin" as "first"
    And the current SmoothLingua statistics should contain exactly:
      | term                        | value                         |
      | Lesson progress             | 25%                           |
      | Completed pages             | 1 of 2                        |
      | Started                     | @first                        |
      | Last submission             | @first                        |
      | Elapsed period (incomplete) | 0 days, 0 hours, 0 minutes     |
    And I remember the current SmoothLingua statistics as "quarter"
    When I reload the page
    Then the current SmoothLingua statistics should match "quarter"
    And the last accepted SmoothLingua work "seed" in "Weighted study" by "robin" was submitted on "2025-01-03T12:00:00Z" as "first"
    When I open "Weighted study" with the SmoothLingua page query "pageid=second"
    And I remember the current SmoothLingua statistics as "before step"
    And I open SmoothLingua work "final"
    And I enter "A draft to keep" in input "1" of SmoothLingua node "draft"
    And I open SmoothLingua work "stepped"
    And I enter "cedar" in input "1" of SmoothLingua node "step-field"
    And I activate "Done step" in SmoothLingua work "step-one"
    Then "Done step" should be available in SmoothLingua work "step-two"
    And the current SmoothLingua statistics should match "before step"
    When I enter "cedar" in input "1" of SmoothLingua node "step-left"
    And I enter "cedar" in input "1" of SmoothLingua node "step-right"
    And I activate "Done step" in SmoothLingua work "step-two"
    Then SmoothLingua work "stepped" should be completed
    And the SmoothLingua statistics value for "Lesson progress" should equal "50%"
    And the SmoothLingua statistics value for "Completed pages" should equal "1 of 2"
    And SmoothLingua input "1" of "draft" should be editable with value "A draft to keep"
    When I open SmoothLingua work "threshold"
    And I remember the last accepted SmoothLingua time for "stepped" in "Weighted study" by "robin" as "before failure"
    And I wait for a later SmoothLingua submission second than "before failure"
    And I enter "willow" in input "1" of SmoothLingua node "sample"
    And I activate "Done" in SmoothLingua work "threshold"
    Then I remember the last accepted SmoothLingua time for "threshold" in "Weighted study" by "robin" as "failed"
    And the SmoothLingua statistics value for "Lesson progress" should equal "50%"
    And the SmoothLingua statistics date "Last submission" should equal "failed"
    And the SmoothLingua statistics should have no date "Completed"
    When I activate "Redo" in SmoothLingua work "threshold"
    And I enter "cedar" in input "1" of SmoothLingua node "sample"
    And I activate "Done" in SmoothLingua work "threshold"
    Then SmoothLingua work "threshold" should be completed
    And the SmoothLingua statistics value for "Lesson progress" should equal "75%"
    And SmoothLingua input "1" of "draft" should be editable with value "A draft to keep"
    When I activate "Done" in SmoothLingua work "final"
    Then I remember the last accepted SmoothLingua time for "final" in "Weighted study" by "robin" as "finish"
    And the SmoothLingua statistics value for "Lesson progress" should equal "100%"
    And the SmoothLingua statistics value for "Completed pages" should equal "2 of 2"
    And the SmoothLingua statistics date "Started" should equal "first"
    And the SmoothLingua statistics date "Completed" should equal "finish"
    And the SmoothLingua statistics date "Last submission" should equal "finish"
    And I remember the current SmoothLingua statistics as "whole"
    When I reload the page
    Then the current SmoothLingua statistics should match "whole"
    When I open "Weighted study" with the SmoothLingua page query "pageid=theory"
    Then the current SmoothLingua statistics should match "whole"
    And the SmoothLingua statistics should appear only in the Moodle side panel

    Examples:
      | mode     |
      | contents |
      | panel    |

  @sl_t02_theory
  Scenario: Pure theory produces neither a completion percentage nor time facts
    Given the following SmoothLingua lesson "Theory" is published in "STATS":
      | page  | id       | parent | type | title           |
      | note  | overview |        | text | Theory overview |
      | guide | copy     |        | file | Field reference |
    When I am on the "Theory" "smoothlingua activity" page logged in as "robin"
    Then the current SmoothLingua statistics should contain exactly:
      | term            | value                 |
      | Lesson progress | No required exercises |
      | Completed pages | 0 of 0                |
    When I open "Theory" with the SmoothLingua page query "pageid=guide"
    Then the current SmoothLingua statistics should contain exactly:
      | term            | value                 |
      | Lesson progress | No required exercises |
      | Completed pages | 0 of 0                |
    And the SmoothLingua statistics should appear only in the Moodle side panel

  @sl_t02_variants
  Scenario: Unequal free routes cannot combine work from different alternatives
    Given the following SmoothLingua lesson "Two field routes" is published in "STATS":
      | id          | parent    | type      | title              | answer |
      | shared      |           | task      | Shared work        |        |
      | shared-form | shared    | question  | Shared sample      | cedar  |
      | routes      |           | variants  | Field routes       |        |
      | short       | routes    | variant   | Ridge route        |        |
      | ridge-one   | short     | task      | Ridge sample one   |        |
      | ridge-left  | ridge-one | question  | Ridge answer one   | cedar  |
      | ridge-two   | short     | task      | Ridge sample two   |        |
      | ridge-right | ridge-two | question  | Ridge answer two   | cedar  |
      | long        | routes    | variant   | Valley route       |        |
      | valley-one  | long      | task      | Valley sample one  |        |
      | valley-left | valley-one| question  | Valley answer one  | cedar  |
      | valley-two  | long      | task      | Valley sample two  |        |
      | valley-mid  | valley-two| question  | Valley answer two  | cedar  |
      | valley-last | long      | task      | Valley sample last |        |
      | valley-end  | valley-last| question | Valley answer last | cedar  |
      | empty       | routes    | variant   | Reading route      |        |
      | guide       | empty     | text      | Field guidance     |        |
    When I am on the "Two field routes" "smoothlingua activity" page logged in as "robin"
    And I open SmoothLingua work "shared"
    And I enter "cedar" in input "1" of SmoothLingua node "shared-form"
    And I activate "Done" in SmoothLingua work "shared"
    Then the SmoothLingua statistics value for "Lesson progress" should equal "33.33%"
    When I press "Ridge route"
    And I open SmoothLingua work "ridge-one"
    And I enter "cedar" in input "1" of SmoothLingua node "ridge-left"
    And I activate "Done" in SmoothLingua work "ridge-one"
    Then the SmoothLingua statistics value for "Lesson progress" should equal "66.66%"
    When I press "Valley route"
    Then the SmoothLingua statistics value for "Lesson progress" should equal "66.66%"
    When I open SmoothLingua work "valley-one"
    And I enter "cedar" in input "1" of SmoothLingua node "valley-left"
    And I activate "Done" in SmoothLingua work "valley-one"
    Then the SmoothLingua statistics value for "Lesson progress" should equal "50%"
    And the SmoothLingua statistics value for "Completed pages" should equal "0 of 1"
    And the SmoothLingua statistics should have no date "Completed"
    When I press "Reading route"
    Then the SmoothLingua statistics value for "Lesson progress" should equal "50%"
    When I press "Ridge route"
    And I open SmoothLingua work "ridge-two"
    And I enter "cedar" in input "1" of SmoothLingua node "ridge-right"
    And I activate "Done" in SmoothLingua work "ridge-two"
    Then the SmoothLingua statistics value for "Lesson progress" should equal "100%"
    And the SmoothLingua statistics value for "Completed pages" should equal "1 of 1"
    And I remember the current SmoothLingua statistics as "completed ridge"
    When I press "Valley route"
    Then the current SmoothLingua statistics should match "completed ridge"
    When I reload the page
    Then the current SmoothLingua statistics should match "completed ridge"

  @sl_t03
  Scenario: Ninety-nine accepted owners reach one hundred and a redo changes only its own history
    Given the SmoothLingua threshold statistics fixture is imported as "Threshold study" in "STATS"
    And the SmoothLingua threshold statistics fixture is imported as "Threshold study copy" in "COPY"
    And "robin" submits the first 99 numbered SmoothLingua speaking works in "Threshold study"
    And "robin" submits the first 1 numbered SmoothLingua speaking works in "Threshold study copy"
    And "wren" submits the first 2 numbered SmoothLingua speaking works in "Threshold study"
    And the last accepted SmoothLingua work "batch-1" in "Threshold study" by "robin" was submitted on "2025-01-03T12:00:00Z" as "first"
    When I am on the "Threshold study" "smoothlingua activity" page logged in as "wren"
    Then the SmoothLingua statistics value for "Lesson progress" should equal "2%"
    And I remember the current SmoothLingua statistics as "other learner"
    When I log out
    And I am on the "Threshold study copy" "smoothlingua activity" page logged in as "robin"
    Then the SmoothLingua statistics value for "Lesson progress" should equal "1%"
    And I remember the current SmoothLingua statistics as "other copy"
    When I am on the "Threshold study" "smoothlingua activity" page
    Then the SmoothLingua statistics value for "Lesson progress" should equal "99%"
    And the SmoothLingua statistics value for "Completed pages" should equal "0 of 1"
    And the SmoothLingua statistics should have no date "Completed"
    When I open SmoothLingua work "final"
    And I enter "cedar" in input "1" of SmoothLingua node "sample"
    And I activate "Done" in SmoothLingua work "final"
    Then I remember the last accepted SmoothLingua time for "final" in "Threshold study" by "robin" as "complete"
    And the SmoothLingua statistics value for "Lesson progress" should equal "100%"
    And the SmoothLingua statistics value for "Completed pages" should equal "1 of 1"
    And the SmoothLingua statistics date "Completed" should equal "complete"
    And the SmoothLingua statistics date "Started" should equal "first"
    And I remember the current SmoothLingua statistics as "first complete"
    When I reload the page
    Then the current SmoothLingua statistics should match "first complete"
    When I open SmoothLingua work "final"
    And I remember the current SmoothLingua statistics frame
    And I activate Redo and wait for the SmoothLingua draft in work "final"
    Then "Done" should be available in SmoothLingua work "final"
    And the current SmoothLingua statistics should match "first complete"
    And the SmoothLingua statistics frame should keep the same document and navigation key
    When I wait for a later SmoothLingua submission second than "complete"
    And I enter "cedar" in input "1" of SmoothLingua node "sample"
    And I activate "Done" in SmoothLingua work "final"
    Then I remember the last accepted SmoothLingua time for "final" in "Threshold study" by "robin" as "successful redo"
    And the SmoothLingua statistics date "Completed" should equal "complete"
    And the SmoothLingua statistics date "Last submission" should equal "successful redo"
    And the SmoothLingua statistics value for "Lesson progress" should equal "100%"
    And the SmoothLingua statistics frame should keep the same document and navigation key
    When I activate Redo and wait for the SmoothLingua draft in work "final"
    And I enter "willow" in input "1" of SmoothLingua node "sample"
    And I activate "Done" in SmoothLingua work "final"
    Then I remember the last accepted SmoothLingua time for "final" in "Threshold study" by "robin" as "failed redo"
    And the SmoothLingua statistics value for "Lesson progress" should equal "99%"
    And the SmoothLingua statistics value for "Completed pages" should equal "0 of 1"
    And the SmoothLingua statistics date "Last submission" should equal "failed redo"
    And the SmoothLingua statistics should have no date "Completed"
    When I activate Redo and wait for the SmoothLingua draft in work "final"
    And I wait for a later SmoothLingua submission second than "failed redo"
    And I enter "cedar" in input "1" of SmoothLingua node "sample"
    And I activate "Done" in SmoothLingua work "final"
    Then I remember the last accepted SmoothLingua time for "final" in "Threshold study" by "robin" as "restored"
    And the SmoothLingua statistics value for "Lesson progress" should equal "100%"
    And the SmoothLingua statistics date "Completed" should equal "restored"
    And the SmoothLingua statistics date "Last submission" should equal "restored"
    And the SmoothLingua statistics date "Started" should equal "first"
    And I remember the current SmoothLingua statistics as "restored full"
    When I reload the page
    Then the current SmoothLingua statistics should match "restored full"
    When I am on the "Threshold study copy" "smoothlingua activity" page
    Then the current SmoothLingua statistics should match "other copy"
    When I log out
    And I am on the "Threshold study" "smoothlingua activity" page logged in as "wren"
    Then the current SmoothLingua statistics should match "other learner"

  @sl_t03_material @mod_smoothlingua_speaking
  Scenario: Confirming required material completes an assigned lesson at the earlier submission time
    Given the following "groups" exist:
      | name       | course | idnumber   |
      | Pair Alder | STATS  | pair-alder |
    And the following "group members" exist:
      | group      | user  |
      | pair-alder | robin |
      | pair-alder | wren  |
    And the following SmoothLingua lesson "Assigned stations" is published in "STATS":
      | id     | parent | type     | title           |
      | routes |        | variants | Station routes  |
      | north  | routes | variant  | North station   |
      | report | north  | speaking | Station report  |
      | south  | routes | variant  | South station   |
      | notes  | south  | file     | Station notes   |
    And the SmoothLingua lesson "Assigned stations" has group mode "Visible groups"
    And I log in as "teacher"
    And I install speaking composition "Pair Alder" in "Pair" mode for "Station routes" in "STATS" with rotation
    And I log out
    When I open SmoothLingua statistics as the learner assigned branch "north" in "Assigned stations" for group "pair-alder"
    And I choose the SmoothLingua composition "Pair Alder"
    And I remember the selected SmoothLingua composition link for the statistics check
    And I open the player speaking chat for "report"
    And I send the speaking text "The first station report is ready."
    And I press speaking "Done"
    Then the speaking status should show "Speaking work submitted."
    And I remember the only accepted SmoothLingua time for "report" in "Assigned stations" as "station submission"
    When I return to the speaking player tab
    And I start the independent SmoothLingua statistics session for the partner of "report" in "Assigned stations" from "robin,wren"
    And I am on the "Assigned stations" "smoothlingua activity" page
    Then I should see "Material viewed" in the "[data-sl-material-status]" "css_element"
    When I reload the page
    Then the SmoothLingua composition "Pair Alder" should show pass "1" as "complete"
    When I switch to the "speaker" SmoothLingua statistics session
    And I reload the page
    Then the SmoothLingua composition "Pair Alder" should show pass "1" as "complete"
    And SmoothLingua swap for "Pair Alder" should be available
    When I confirm SmoothLingua swap for "Pair Alder" with "pointer"
    Then the SmoothLingua composition "Pair Alder" should show "Confirmation accepted. Waiting for the other participants."
    When I switch to the "partner" SmoothLingua statistics session
    And I reload the page
    Then SmoothLingua swap for "Pair Alder" should be available
    When I confirm SmoothLingua swap for "Pair Alder" with "pointer"
    Then the SmoothLingua composition "Pair Alder" should show pass "2" as "incomplete"
    When I switch to the "speaker" SmoothLingua statistics session
    And I open the remembered SmoothLingua composition link for the statistics check
    Then the SmoothLingua composition "Pair Alder" should show pass "2" as "incomplete"
    And "[data-sl-material-view]" "css_element" should not exist
    And the current SmoothLingua statistics should contain exactly:
      | term                        | value                      |
      | Lesson progress             | 0%                         |
      | Completed pages             | 0 of 1                     |
      | Started                     | @station submission        |
      | Last submission             | @station submission        |
      | Elapsed period (incomplete) | 0 days, 0 hours, 0 minutes  |
    And I remember the current SmoothLingua statistics frame
    And I wait for a later SmoothLingua submission second than "station submission"
    When I choose the SmoothLingua composition "Pair Alder"
    Then I should see "Material viewed" in the "[data-sl-material-status]" "css_element"
    And the current SmoothLingua statistics should contain exactly:
      | term            | value                     |
      | Lesson progress | 100%                      |
      | Completed pages | 1 of 1                    |
      | Started         | @station submission       |
      | Completed       | @station submission       |
      | Last submission | @station submission       |
      | Elapsed period  | 0 days, 0 hours, 0 minutes |
    And the SmoothLingua statistics should remain in the remembered document
    And I remember the current SmoothLingua statistics as "material acknowledgement"
    When I reload the page
    Then the current SmoothLingua statistics should match "material acknowledgement"
    And the SmoothLingua composition "Pair Alder" should show pass "2" as "complete"

  @sl_t04
  Scenario Outline: Real ordinary and voice submissions give the same calendar interval across the DST change
    Given the following "users" exist:
      | username | firstname | lastname | lang   | timezone   |
      | author   | Robin     | Field    | <lang> | <timezone> |
    And the following "course enrolments" exist:
      | user   | course | role    |
      | author | STATS  | student |
    And the following SmoothLingua lesson "Calendar study" is published in "STATS":
      | id          | parent | type     | title              | answer |
      | start       |        | task     | First observation  |        |
      | first-input | start  | question | First sample       | cedar  |
      | voice       |        | speaking | Voice observation  |        |
      | record      |        | task     | Observation report |        |
      | report      | record | question | Report text        |        |
    And I log in as "teacher"
    And I open SmoothLingua review settings for "STATS"
    And I save SmoothLingua review settings with peer "0" and teacher "1"
    And I log out
    And "author" submits SmoothLingua task "start" in "Calendar study" as "initial":
      | field       | value |
      | first-input | cedar |
    And "author" submits SmoothLingua voice work "voice" in "Calendar study"
    And the last accepted SmoothLingua work "start" in "Calendar study" by "author" was submitted on "2024-03-30T00:15:00Z" as "start"
    And the last accepted SmoothLingua work "voice" in "Calendar study" by "author" was submitted on "2024-04-01T01:26:00Z" as "voice"
    When I am on the "Calendar study" "smoothlingua activity" page logged in as "author"
    Then the current SmoothLingua statistics should contain exactly:
      | term                | value      |
      | <progress>          | <partial>  |
      | <pages>             | <zero>     |
      | <started>           | @start     |
      | <last>              | @voice     |
      | <incomplete>        | <duration> |
    And the SmoothLingua statistics time for "<started>" should display "<firstclock>"
    And the SmoothLingua statistics time for "<last>" should display "<lastclock>"
    When I open SmoothLingua work "record"
    And I enter "A real field report" in input "1" of SmoothLingua node "report"
    And I click on "[data-sl-node-source='record'] [data-sl-work-action='submit']" "css_element"
    Then the SmoothLingua statistics value for "<progress>" should equal "100%"
    And I remember the last accepted SmoothLingua time for "record" in "Calendar study" by "author" as "live final"
    And the SmoothLingua statistics date "<finished>" should equal "live final"
    And I remember the current SmoothLingua statistics as "calendar ajax"
    When I reload the page
    Then the current SmoothLingua statistics should match "calendar ajax"
    Given the last accepted SmoothLingua work "record" in "Calendar study" by "author" was submitted on "2024-04-01T01:26:00Z" as "historic finish"
    And I run all adhoc tasks
    When I reload the page
    Then the current SmoothLingua statistics should contain exactly:
      | term         | value            |
      | <progress>   | 100%             |
      | <pages>      | <one>            |
      | <started>    | @start           |
      | <finished>   | @historic finish |
      | <last>       | @historic finish |
      | <elapsed>    | <duration>       |
    And the SmoothLingua statistics time for "<finished>" should display "<lastclock>"
    And I remember the current SmoothLingua statistics as "before teacher"
    When I log out
    And I log in as "teacher"
    And I open the SmoothLingua teacher queue for "STATS"
    And I follow "Open review for Observation report"
    And I press "Confirm review"
    Then I should see "Review confirmed."
    When I log out
    And I am on the "Calendar study" "smoothlingua activity" page logged in as "author"
    Then the current SmoothLingua statistics should match "before teacher"
    When I open SmoothLingua work "record"
    And I remember the current SmoothLingua statistics frame
    And I click on "[data-sl-node-source='record'] [data-sl-work-action='redo']" "css_element"
    Then the current SmoothLingua statistics should match "before teacher"
    When I enter "A new field report" in input "1" of SmoothLingua node "report"
    And I click on "[data-sl-node-source='record'] [data-sl-work-action='submit']" "css_element"
    Then I remember the last accepted SmoothLingua time for "record" in "Calendar study" by "author" as "live redo"
    And the current SmoothLingua statistics should contain exactly:
      | term         | value            |
      | <progress>   | 100%             |
      | <pages>      | <one>            |
      | <started>    | @start           |
      | <finished>   | @historic finish |
      | <last>       | @live redo       |
      | <elapsed>    | <duration>       |
    And the SmoothLingua statistics frame should keep the same document and navigation key
    And I remember the current SmoothLingua statistics as "calendar redo ajax"
    When I reload the page
    Then the current SmoothLingua statistics should match "calendar redo ajax"

    Examples:
      | lang | timezone      | progress         | pages               | started            | finished         | last                       | incomplete                       | elapsed            | partial | zero   | one    | duration                       | firstclock | lastclock |
      | en   | UTC           | Lesson progress  | Completed pages     | Started            | Completed        | Last submission            | Elapsed period (incomplete)      | Elapsed period     | 66.66%  | 0 of 1 | 1 of 1 | 2 days, 1 hour, 11 minutes     | 12:15 AM   | 1:26 AM   |
      | ru   | Europe/Berlin | Прохождение урока | Завершённые страницы | Начало прохождения | Завершение урока | Последнее сданное задание | Период прохождения (не завершён) | Период прохождения | 66,66%  | 0 из 1 | 1 из 1 | 2 дня, 1 час, 11 минут         | 1:15       | 3:26      |
