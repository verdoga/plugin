@mod_smoothlingua @mod_smoothlingua_import_admin @javascript
Feature: Administer SmoothLingua imports

  Background:
    Given the following "users" exist:
      | username |
      | alice    |
      | bob      |
    And the following "roles" exist:
      | shortname |
      | importer  |
    And the following "role capability" exists:
      | role                           | importer |
      | moodle/site:config             | allow    |
      | mod/smoothlingua:import        | allow    |
      | moodle/course:manageactivities | allow    |
    And the following "system role assigns" exist:
      | user  | role     | contextlevel |
      | alice | importer | System       |
      | bob   | importer | System       |
    And the following "courses" exist:
      | shortname | fullname             | format |
      | MATCHA    | Shared import course | topics |
      | MATCHB    | Shared import course | topics |

  Scenario: SmoothLingua links are grouped under one administration category
    Given I log in as "admin"
    When I navigate to "Plugins > Activity modules" in site administration
    Then I should see "1" occurrences of "SmoothLingua" in the "#adminsettings" "css_element"
    When I click on "Category: SmoothLingua" "link" in the "#adminsettings" "css_element"
    Then I should see "Category: SmoothLingua"
    And I should see "3" node occurrences of type "h3" in the "#adminsettings" "css_element"
    And "SmoothLingua" "link" should not exist in the "#adminsettings" "css_element"
    When I click on "Imports" "link" in the "#adminsettings" "css_element"
    Then the url should match "/mod/smoothlingua/imports\.php$"
    And I should see "There are no imports to display."
    When I visit "/admin/category.php?category=modsmoothlingua"
    And I click on "Review overview" "link" in the "#adminsettings" "css_element"
    Then the url should match "/mod/smoothlingua/reviewoverview\.php$"
    And I should see "Review overview"
    When I visit "/admin/category.php?category=modsmoothlingua"
    And I click on "Settings" "link" in the "#adminsettings" "css_element"
    Then the url should match "/admin/settings\.php\?section=modsettingsmoothlingua$"
    And I should see "Path to ffprobe"

  Scenario: The overview links to distinct reports across owners and statuses
    Given the following "courses" exist:
      | shortname | fullname       |
      | NORTH     | Northern Study |
      | SOUTH     | Southern Study |
    And the following SmoothLingua import summaries exist:
      | package            | owner | course | phase      | status         | target | diagnostic          |
      | <queued>.zip       | alice | NORTH  | checking   | queued         |        |                     |
      | running.zip        | alice | NORTH  | preparing  | running        |        |                     |
      | retrying.zip       | bob   | SOUTH  | preparing  | retrying       |        |                     |
      | selection.zip      | bob   | SOUTH  | planning   | awaitingchoice |        |                     |
      | paused.zip         | bob   | SOUTH  | preparing  | paused         |        |                     |
      | completed.zip      | alice | NORTH  | cleaning   | done           | done   |                     |
      | failed.zip         | alice | NORTH  | cleaning   | failed         | failed |                     |
      | cleanup-queued.zip | alice | NORTH  | cleaning   | queued         | purged |                     |
      | cleanup-held.zip   | bob   | SOUTH  | cleaning   | cleanupblocked | purged | importpurgeconflict |
    And I log in as "admin"
    When I visit "/mod/smoothlingua/imports.php"
    Then I should see "5" node occurrences of type "th" in the "#region-main table thead" "css_element"
    And I should see "Uploaded" in the "#region-main table thead" "css_element"
    And I should see "9" node occurrences of type "tr" in the "#region-main table tbody" "css_element"
    And "#region-main table tbody td:first-child a" "css_element" should not exist
    And the following should exist in the "generaltable" table:
      | Package file       | Course         | Status                      | Report      |
      | <queued>.zip       | Northern Study | Queued                      | View report |
      | running.zip        | Northern Study | Running                     | View report |
      | retrying.zip       | Southern Study | Waiting to retry            | View report |
      | selection.zip      | Southern Study | Awaiting a selection        | View report |
      | paused.zip         | Southern Study | Paused                      | View report |
      | completed.zip      | Northern Study | Completed                   | View report |
      | failed.zip         | Northern Study | Failed                      | View report |
      | cleanup-queued.zip | Northern Study | Permanent cleanup requested | View report |
      | cleanup-held.zip   | Southern Study | Permanent cleanup blocked   | View report |
    When I click on "View report" "link" in the "<queued>.zip" "table_row"
    Then the SmoothLingua report identifies package "<queued>.zip"
    And I should see "Northern Study"
    And I should see "Add lessons"
    And I should see "Checking the package"
    And I should see "Uploaded"
    And I should see "Last updated"
    And I should see "Lessons prepared: 0 of 0. Lessons published: 0 of 0."
    And I should see "Import steps completed: 0 of 0."
    When I follow "Back to imports"
    And I click on "View report" "link" in the "cleanup-held.zip" "table_row"
    Then the SmoothLingua report identifies package "cleanup-held.zip"
    And I should see "Southern Study"
    And I should see "Permanent cleanup blocked" in the "//dt[.='Status']/following-sibling::dd[1]" "xpath_element"
    And I should see "Cleanup diagnostic"
    And I should see "Protected files, linked records or unverified ownership prevented removal of the import history."
    When I follow "Back to imports"
    Then the url should match "/mod/smoothlingua/imports\.php$"

  Scenario: Delegated importers see only their own jobs and only the author can answer a choice
    Given the SmoothLingua package "bobs-choice.zip" for course "Shared import course" is accepted for "bob"
    And I run Moodle ad hoc tasks until SmoothLingua package "bobs-choice.zip" awaits a selection
    And the SmoothLingua package "alices-package.zip" for course "Shared import course" is accepted for "alice"
    And I log in as "alice"
    When I visit "/mod/smoothlingua/imports.php"
    Then I should see "alices-package.zip"
    And I should not see "bobs-choice.zip"
    When I open the SmoothLingua report for package "alices-package.zip"
    Then the SmoothLingua report identifies package "alices-package.zip"
    And "Pause import" "button" should exist
    And the SmoothLingua report for package "bobs-choice.zip" should deny access without exposing the package
    And the SmoothLingua cleanup confirmation for package "bobs-choice.zip" should deny access without exposing the package
    And a missing SmoothLingua import report should deny access
    When I log out
    And I log in as "bob"
    And I open the SmoothLingua report for package "bobs-choice.zip"
    Then I should see "Awaiting a selection"
    And I should see "Shared import course (MATCHA)"
    And I should see "Shared import course (MATCHB)"
    And "Confirm selection" "button" should exist
    When I log out
    And I log in as "admin"
    And I open the SmoothLingua report for package "bobs-choice.zip"
    Then the SmoothLingua report identifies package "bobs-choice.zip"
    And I should see "Awaiting a selection"
    And "Pause import" "button" should exist
    And "Permanently clean up import" "button" should exist
    And "Confirm selection" "button" should not exist

  Scenario: A paused queued import survives stale dispatch and progresses after resume
    Given the SmoothLingua package "resume.zip" for course "Shared import course" is accepted for "alice"
    And I log in as "alice"
    When I open the SmoothLingua report for package "resume.zip"
    Then I should see "Import steps completed: 0 of 1."
    When I press "Pause import"
    Then the SmoothLingua report identifies package "resume.zip"
    And I should see "Import paused."
    When I reload the page
    And I run all adhoc tasks
    And I reload the page
    Then I should see "Paused" in the "//dt[.='Status']/following-sibling::dd[1]" "xpath_element"
    And I should see "Import steps completed: 0 of 1."
    And "Pause import" "button" should not exist
    And "Resume import" "button" should exist
    And "Permanently clean up import" "button" should exist
    When I press "Resume import"
    Then the SmoothLingua report identifies package "resume.zip"
    And I should see "Import resumed."
    And I should see "Queued" in the "//dt[.='Status']/following-sibling::dd[1]" "xpath_element"
    And "Pause import" "button" should exist
    And "Resume import" "button" should not exist
    When I run Moodle ad hoc tasks until SmoothLingua package "resume.zip" awaits a selection
    And I reload the page
    Then the SmoothLingua report identifies package "resume.zip"
    And I should see "Awaiting a selection"
    And I should see "Lessons prepared: 0 of 1. Lessons published: 0 of 1."
    And "Confirm selection" "button" should exist

  Scenario: Cancellation preserves an import and confirmed cleanup removes its history despite missing working files
    Given the following "users" exist:
      | username |
      | learner  |
    And the following "courses" exist:
      | shortname | fullname          | format |
      | PUBLISHED | Published lessons | topics |
    And the following "course enrolments" exist:
      | user    | course    | role    |
      | learner | PUBLISHED | student |
    And the following SmoothLingua lesson "Reading guide" is published in "PUBLISHED":
      | id      | parent | type     | title                 |
      | task    |        | task     | Practice reading      |
      | entry   | task   | question | Describe the text     |
      | handout |        | file     | Original guide text.  |
    And the SmoothLingua package "missing-files.zip" for course "Shared import course" is accepted for "alice"
    And the SmoothLingua package "keep-this.zip" for course "Shared import course" is accepted for "alice"
    And I run Moodle ad hoc tasks until SmoothLingua package "missing-files.zip" awaits a selection
    And I run Moodle ad hoc tasks until SmoothLingua package "keep-this.zip" awaits a selection
    And the working directory for SmoothLingua package "missing-files.zip" is manually removed
    And I am on the "Reading guide" "smoothlingua activity" page logged in as "learner"
    And I should see "Practice reading"
    And I focus the Moodle action menu for SmoothLingua node "handout"
    And I press the enter key
    And following "Download media" in the ".dropdown-menu.show" "css_element" should download a file that:
      | Contains text | Original guide text. |
    And I log out
    And I log in as "alice"
    When I open the SmoothLingua report for package "missing-files.zip"
    And I press "Pause import"
    And I press "Permanently clean up import"
    Then I should see "missing-files.zip"
    And I should see "Permanently remove the uploaded ZIP, working files and records"
    And I should see "Published lessons will remain in Moodle."
    And I should see "You cannot resume this import after confirming."
    When I press "Cancel"
    Then the SmoothLingua report identifies package "missing-files.zip"
    And I should see "Paused" in the "//dt[.='Status']/following-sibling::dd[1]" "xpath_element"
    And "Resume import" "button" should exist
    When I follow "Back to imports"
    Then I should see "Paused" in the table row containing "missing-files.zip"
    When I click on "View report" "link" in the "missing-files.zip" "table_row"
    And I press "Permanently clean up import"
    And I press "Permanently clean up"
    Then the url should match "/mod/smoothlingua/imports\.php$"
    And I should see "Permanent cleanup requested."
    And I should see "Permanent cleanup requested" in the table row containing "missing-files.zip"
    When I click on "View report" "link" in the "missing-files.zip" "table_row"
    Then I should see "Permanent cleanup requested" in the "//dt[.='Status']/following-sibling::dd[1]" "xpath_element"
    And "Pause import" "button" should not exist
    And "Resume import" "button" should not exist
    And "Confirm selection" "button" should not exist
    And "Permanently clean up import" "button" should not exist
    When I run Moodle ad hoc tasks until SmoothLingua package "missing-files.zip" is ready for history purge
    And I run the scheduled task "\mod_smoothlingua\task\recover_imports"
    And I follow "Back to imports"
    Then I should not see "missing-files.zip"
    And I should see "Awaiting a selection" in the table row containing "keep-this.zip"
    And SmoothLingua package "missing-files.zip" has no stored import history or ZIP records
    And the SmoothLingua report for package "missing-files.zip" should deny access without exposing the package
    When I log out
    And I am on the "Reading guide" "smoothlingua activity" page logged in as "learner"
    Then I should see "Practice reading"
    When I focus the Moodle action menu for SmoothLingua node "handout"
    And I press the enter key
    Then following "Download media" in the ".dropdown-menu.show" "css_element" should download a file that:
      | Contains text | Original guide text. |
