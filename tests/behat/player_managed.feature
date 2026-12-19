@mod @mod_smoothlingua
Feature: Read the currently assigned SmoothLingua variant
  As an enrolled learner with two assignments
  I want to switch between the materials I can currently read
  So that I can keep working on the common exercises during this visit

  Background:
    Given the following "users" exist:
      | username | firstname | lastname | email             | lang |
      | robin    | Robin     | Reed     | robin@example.com | en   |
      | wren     | Wren      | Wood     | wren@example.com  | en   |
      | coach    | Taylor    | Finch    | coach@example.com | en   |
      | lee      | Lee       | Finch    | lee@example.com   | en   |
      | jay      | Jay       | Finch    | jay@example.com   | en   |
    And the following "courses" exist:
      | fullname     | shortname | format |
      | Course Cedar | CEDAR     | topics |
    And the following "course enrolments" exist:
      | user  | course | role    |
      | robin | CEDAR  | student |
      | wren  | CEDAR  | student |
      | jay   | CEDAR  | student |
      | coach | CEDAR  | editingteacher |
      | lee   | CEDAR  | student |
    And the following "groups" exist:
      | name   | course | idnumber |
      | Pair A | CEDAR  | cedar-a  |
      | Pair B | CEDAR  | cedar-b  |
      | Pair C | CEDAR  | cedar-c  |
    And the following "group members" exist:
      | group   | user  |
      | cedar-a | robin |
      | cedar-a | wren  |
      | cedar-b | robin |
      | cedar-b | jay   |
      | cedar-c | robin |
      | cedar-c | lee   |
    And the following SmoothLingua lesson "Cedar fieldwork" is published in "CEDAR":
      | id        | parent    | type     | title               | answer | page  |
      | routes    |           | variants | Cedar routes        |        | field |
      | shared    | routes    | text     | Common field notice |        | field |
      | sharedjob | routes    | task     | Common field work   |        | field |
      | sharedq   | sharedjob | question | Common field colour | red    | field |
      | north     | routes    | variant  | North               |        | field |
      | northdoc  | north     | file     | North cedar handout |        | field |
      | northjob  | north     | task     | North field work    |        | field |
      | northq    | northjob  | question | North field colour  | red    | field |
      | south     | routes    | variant  | South               |        | field |
      | southdoc  | south     | file     | South cedar handout |        | field |
      | southjob  | south     | task     | South field work    |        | field |
      | southq    | southjob  | question | South field colour  | red    | field |
      | notesjob  |           | task     | Notes practice      |        | notes |
      | notesq    | notesjob  | question | Notes field colour  | red    | notes |
    And the SmoothLingua lesson "Cedar fieldwork" has group mode "Visible groups"
    And I log in as "coach"
    And I open the SmoothLingua "speech" assignments page for "CEDAR"
    And I set the field "Select Cedar routes" to "1"
    And I preview SmoothLingua "Replace groups" in "Pair" mode for "Pair A,Pair B,Pair C"
    And I press "Apply changes"
    And I log out

  @javascript @sl_managed_native
  Scenario: Returning to the same assignment restores local work and keeps the common nodes mounted
    Given I am on the "Cedar fieldwork" "smoothlingua activity" page logged in as "robin"
    And I choose the SmoothLingua composition "Pair A"
    And I open SmoothLingua work "sharedjob"
    And I enter "Common draft" in input "1" of SmoothLingua node "sharedq"
    And I remember the SmoothLingua common field node "sharedq"
    And I enter "Draft A" in SmoothLingua branch work "1"
    When I choose the SmoothLingua composition "Pair B"
    Then the SmoothLingua common field node "sharedq" should still be mounted
    And SmoothLingua input "1" of "sharedq" should be editable with value "Common draft"
    And SmoothLingua branch work "1" should be editable with value ""
    When I enter "Draft B" in SmoothLingua branch work "1"
    And I choose the SmoothLingua composition "Pair A"
    Then SmoothLingua branch work "1" should be editable with value "Draft A"
    And the SmoothLingua common field node "sharedq" should still be mounted
    When I reload the page
    And I open SmoothLingua work "sharedjob"
    Then SmoothLingua input "1" of "sharedq" should be editable with value ""
    And SmoothLingua branch work "1" should be editable with value ""

  @javascript @sl_managed_native
  Scenario: A released older response cannot change the later selection or announce it
    Given I am on the "Cedar fieldwork" "smoothlingua activity" page logged in as "robin"
    And I remember two SmoothLingua compositions with the same branch
    And I choose remembered SmoothLingua composition "matching second"
    And I enter "Current composition" in SmoothLingua branch work "1"
    When I deliver a late read for "matching first" after selecting "matching second" in SmoothLingua
    Then the late SmoothLingua read should preserve the newer panel and focus
    And SmoothLingua branch work "1" should be editable with value "Current composition"

  @javascript @sl_managed_native
  Scenario: A progress change on another page updates the dedicated statistics block
    Given I am on the "Cedar fieldwork" "smoothlingua activity" page logged in as "robin"
    And I choose the SmoothLingua composition "Pair A"
    And I open SmoothLingua work "sharedjob"
    And I enter "Common draft" in input "1" of SmoothLingua node "sharedq"
    And I remember the SmoothLingua common field node "sharedq"
    And I open the SmoothLingua settings drawer
    And I should see "0 of 2" in the "[data-sl-statistics]" "css_element"
    And the SmoothLingua navigation mode should be "contents"
    And I open the same SmoothLingua activity in a separate Moodle session for "robin"
    And I select SmoothLingua page "Notes" in the "contents" navigation
    And I open SmoothLingua work "notesjob"
    And I enter "red" in input "1" of SmoothLingua node "notesq"
    And I activate "Done" in SmoothLingua work "notesjob"
    And SmoothLingua work "notesjob" should be completed
    And I return to the "first" SmoothLingua learner session
    When I choose the SmoothLingua composition "Pair B"
    Then the SmoothLingua common field node "sharedq" should still be mounted
    And SmoothLingua input "1" of "sharedq" should be editable with value "Common draft"
    And I open the SmoothLingua settings drawer
    And I should see "1 of 2" in the "[data-sl-statistics]" "css_element"
    And the SmoothLingua navigation mode should be "contents"

  @javascript @sl_managed_native
  Scenario Outline: An explicit repeat selection removes a revoked branch and keeps confirmed common content
    Given I am on the "Cedar fieldwork" "smoothlingua activity" page logged in as "robin"
    And I choose the SmoothLingua composition "Pair B"
    And I bookmark the current SmoothLingua branch resources
    And I open SmoothLingua work "sharedjob"
    And I enter "Common draft" in input "1" of SmoothLingua node "sharedq"
    And I remember the SmoothLingua common field node "sharedq"
    And Moodle deletes group "Pair B" in course "CEDAR"
    When I activate SmoothLingua composition "Pair B" with "<input>"
    Then the removed SmoothLingua composition "Pair B" should be unavailable
    And the SmoothLingua common field node "sharedq" should still be mounted
    And SmoothLingua input "1" of "sharedq" should be editable with value "Common draft"
    And the bookmarked SmoothLingua branch resources should be denied
    And I choose the SmoothLingua composition "Pair A"

    Examples:
      | input   |
      | pointer |
      | Enter   |

  @javascript @sl_managed_native
  Scenario: The denied view remains unchanged after a learner loses assignment B
    Given I am on the "Cedar fieldwork" "smoothlingua activity" page logged in as "robin"
    And I choose the SmoothLingua composition "Pair B"
    And I bookmark the current SmoothLingua branch resources
    And I choose the SmoothLingua composition "Pair A"
    And Moodle deletes group "Pair B" in course "CEDAR"
    When I activate SmoothLingua composition "Pair B" with "pointer"
    Then the removed SmoothLingua composition "Pair B" should be unavailable
    And the bookmarked SmoothLingua branch resources should be denied
    And I should see "Common field notice"
    And I reload the page
    And the removed SmoothLingua composition "Pair B" should be unavailable

  @javascript @sl_managed_native
  Scenario: Reassigning the common field to a different owner requires a fresh authorised page
    Given I am on the "Cedar fieldwork" "smoothlingua activity" page logged in as "robin"
    And I choose the SmoothLingua composition "Pair A"
    And I open SmoothLingua work "sharedjob"
    And I enter "Draft from the old owner" in input "1" of SmoothLingua node "sharedq"
    And I observe a native SmoothLingua refresh for the next revision
    And the following SmoothLingua lesson "Cedar fieldwork" is published in "CEDAR":
      | id        | parent    | type     | title               | answer | page  |
      | routes    |           | variants | Cedar routes        |        | field |
      | shared    | routes    | text     | Common field notice |        | field |
      | newshared | routes    | task     | Updated common work |        | field |
      | sharedq   | newshared | question | Common field colour | red    | field |
      | north     | routes    | variant  | North               |        | field |
      | northdoc  | north     | file     | North cedar handout |        | field |
      | northjob  | north     | task     | North field work    |        | field |
      | northq    | northjob  | question | North field colour  | red    | field |
      | south     | routes    | variant  | South               |        | field |
      | southdoc  | south     | file     | South cedar handout |        | field |
      | southjob  | south     | task     | South field work    |        | field |
      | southq    | southjob  | question | South field colour  | red    | field |
      | notesjob  |           | task     | Notes practice      |        | notes |
      | notesq    | notesjob  | question | Notes field colour  | red    | notes |
    When I activate SmoothLingua composition "Pair B" with "pointer"
    Then the changed SmoothLingua revision should open a fresh authorised document
    And I open SmoothLingua work "newshared"
    And SmoothLingua input "1" of "sharedq" should be editable with value ""
    And I should not see "Common field work"
    And the SmoothLingua primary heading should be "Cedar fieldwork"

  @javascript @sl_managed_native
  Scenario: Capability loss removes both navigation controls and offers a working exit
    Given I am on the "Cedar fieldwork" "smoothlingua activity" page logged in as "robin"
    And I choose the SmoothLingua composition "Pair B"
    And I bookmark the current SmoothLingua branch resources
    And Moodle prohibits "view" for role "student" in SmoothLingua lesson "Cedar fieldwork"
    When I activate SmoothLingua composition "Pair A" with "pointer"
    Then the SmoothLingua protected content, lesson heading and both lesson navigations should be unavailable
    And the bookmarked SmoothLingua branch resources should be denied
    And "[data-sl-exit] a[href*='/mod/smoothlingua/view.php']" "css_element" should be visible
    And I click on "Reload" "link" in the "[data-sl-exit]" "css_element"
    And "[data-sl-lesson]" "css_element" should not exist

  @sl_managed_native
  Scenario: Without JavaScript each managed selection is an ordinary authorised page read
    Given I am on the "Cedar fieldwork" "smoothlingua activity" page logged in as "robin"
    Then "//a[normalize-space(.)='Pair B' and contains(@href,'view.php') and contains(@href,'assignment=')]" "xpath_element" should exist
    When I choose the SmoothLingua composition "Pair B"
    And I choose the SmoothLingua composition "Pair C"
    And I choose the SmoothLingua composition "Pair A"
    And I choose the SmoothLingua composition "Pair B"
    Then the url should match "view.php.*assignment="
    And I bookmark the current SmoothLingua branch resources
    And the bookmarked SmoothLingua branch resources should be available
    And Moodle deletes group "Pair B" in course "CEDAR"
    When I reload the page
    Then the removed SmoothLingua composition "Pair B" should be unavailable
    And I should see "Common field notice"
    And "[data-sl-variant-panel] [data-sl-work-owner]" "css_element" should not exist
    And the bookmarked SmoothLingua branch resources should be denied
    And I choose the SmoothLingua composition "Pair A"

  @javascript @sl_managed_native
  Scenario: Without an assignment binding the authored variants work locally
    Given I log in as "coach"
    And I open the SmoothLingua "speech" assignments page for "CEDAR"
    And I set the field "Select Cedar routes" to "1"
    And I preview SmoothLingua "Set individual mode" in "Individual" mode for ""
    And I press "Apply changes"
    And I log out
    And I am on the "Cedar fieldwork" "smoothlingua activity" page logged in as "robin"
    And "//button[@role='tab' and @tabindex='0'][.//*[@data-sl-card-title-text][normalize-space(.)='North']]" "xpath_element" should exist
    And "[data-sl-lesson] [role='tab'][aria-selected='true']" "css_element" should not exist
    And I observe the SmoothLingua managed Fragment requests on this page
    When I press "South"
    Then I should see "South field work"
    And I set the focus on the "South" "button"
    And I press the home key
    And I should see "North field work"
    And I should not see "South field work"
    And the SmoothLingua tabs should have made no managed Fragment request

  @javascript @sl_v01
  Scenario Outline: A live managed selection and submission preserve the document's navigation mode
    Given the test user "robin" has Moodle profile language "<lang>"
    And I log in as "robin"
    And I save my SmoothLingua profile navigation as "<before>" through Moodle preferences
    And I open "Cedar fieldwork" with the SmoothLingua page query "pageid=field"
    And I choose the SmoothLingua composition "Pair A"
    And I open SmoothLingua work "sharedjob"
    And I enter "Common draft" in input "1" of SmoothLingua node "sharedq"
    And I remember the SmoothLingua common field node "sharedq"
    And the SmoothLingua navigation mode should be "<before>"
    And I open the same SmoothLingua activity in a separate Moodle session for "robin"
    And I save my SmoothLingua profile navigation as "<after>" through Moodle preferences
    And the SmoothLingua lesson "New neighbour" with one page is published in "CEDAR"
    And Moodle places SmoothLingua lesson "New neighbour" before "Cedar fieldwork"
    And I return to the "first" SmoothLingua learner session
    When I choose the SmoothLingua composition "Pair B"
    Then the SmoothLingua document language should be "<lang>"
    And the SmoothLingua common field node "sharedq" should still be mounted
    And SmoothLingua input "1" of "sharedq" should be editable with value "Common draft"
    And the SmoothLingua navigation mode should be "<before>"
    And the SmoothLingua primary heading should be "Cedar fieldwork"
    And the SmoothLingua page heading should be "Field"
    And the SmoothLingua footer should list these targets:
      | rel  | label                           | activity        | page          |
      | prev | <previous> — New neighbour     | New neighbour   | new-neighbour |
      | next | <next> — Notes                 | Cedar fieldwork | notes         |
    When I enter "red" in input "1" of SmoothLingua node "sharedq"
    And I activate "<done>" in SmoothLingua work "sharedjob"
    Then SmoothLingua work "sharedjob" should show exactly one perfect result "<perfect>" beside "<redo>"
    And the SmoothLingua navigation mode should be "<before>"
    When I reload the page
    Then the SmoothLingua navigation mode should be "<after>"
    And the SmoothLingua primary heading should be "Cedar fieldwork"
    And the SmoothLingua page heading should be "Field"

    Examples:
      | before   | after    | lang | done   | redo             | perfect    | previous         | next                |
      | contents | panel    | en   | Done   | Redo             | Well done! | Previous lesson  | Next page           |
      | panel    | contents | ru   | Готово | Выполнить заново | Отлично!   | Предыдущий урок  | Следующая страница  |


  @javascript @sl_v02
  Scenario Outline: A native managed read withdraws an obsolete protected view and rechecks the learner's access
    Given I am on the "Cedar fieldwork" "smoothlingua activity" page logged in as "robin"
    And I choose the SmoothLingua composition "Pair B"
    And I bookmark the current SmoothLingua branch resources
    And I open SmoothLingua work "sharedjob"
    And I enter "Old owner draft" in input "1" of SmoothLingua node "sharedq"
    When the mounted Cedar lesson becomes stale because of "<reason>"
    And I activate SmoothLingua composition "Pair A" with "pointer"
    Then the SmoothLingua protected view should recover correctly after "<reason>"

    Examples:
      | reason          |
      | revoked access  |
      | a revised owner |
