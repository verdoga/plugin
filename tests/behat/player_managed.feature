@mod @mod_smoothlingua
Feature: Read the currently assigned SmoothLingua variant
  As an enrolled learner with two assignments
  I want to switch between the materials I can currently read
  So that I can keep working on the common exercises during this visit

  # Native cases use Moodle groups. The provider-only cases have a separate tag.
  # Robin belongs to the two assignments A (with Wren) and B (with Jay). The lesson has two practice pages.
  # Each branch owns its distinct card, file and ordinary work. B also has partner speaking and a captioned player.
  # Recorded work is a separate, read-only common exercise. Common input accepts an unsaved draft.
  # A bookmark records a real successful response in Robin's session, its URL and a branch-specific content marker.
  # Repeat requests use the same session and leave the open lesson in place. HTTP probes run after passive media observation.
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
  Scenario: A progress change on another page updates both navigation regions together
    Given I am on the "Cedar fieldwork" "smoothlingua activity" page logged in as "robin"
    And I choose the SmoothLingua composition "Pair A"
    And I open SmoothLingua work "sharedjob"
    And I enter "Common draft" in input "1" of SmoothLingua node "sharedq"
    And I remember the SmoothLingua common field node "sharedq"
    And I should see "0 of 2 practice pages completed" in the "[data-sl-page-select]" "css_element"
    And I should see "0 of 2 practice pages completed" in the ".block_smoothlingua_toc" "css_element"
    And I open the same SmoothLingua activity in a separate Moodle session for "robin"
    And I click on "Notes" "link"
    And I open SmoothLingua work "notesjob"
    And I enter "red" in input "1" of SmoothLingua node "notesq"
    And I activate "Done" in SmoothLingua work "notesjob"
    And SmoothLingua work "notesjob" should be completed
    And I return to the "first" SmoothLingua learner session
    When I choose the SmoothLingua composition "Pair B"
    Then the SmoothLingua common field node "sharedq" should still be mounted
    And SmoothLingua input "1" of "sharedq" should be editable with value "Common draft"
    And I should see "1 of 2 practice pages completed" in the "[data-sl-page-select]" "css_element"
    And I should see "1 of 2 practice pages completed" in the ".block_smoothlingua_toc" "css_element"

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

  # The retired provider rewrites the role or participant under one ID. P5 and R5 cover Moodle roster changes and pass transitions.
  @javascript @sl_legacy_assignment_provider
  Scenario Outline: Changing a personal assignment under the same ID invalidates a previous branch draft
    Given the following config values are set as admin:
      | assignmentsprovider | local_smoothlingua_displayqa | mod_smoothlingua |
      | speakingprovider    | local_smoothlingua_displayqa | mod_smoothlingua |
      | meetingprovider     | local_smoothlingua_displayqa | mod_smoothlingua |
      | reviewprovider      | local_smoothlingua_displayqa | mod_smoothlingua |
    And the SmoothLingua managed A/B lesson is published as "Managed lesson" in course "CEDAR" for "robin"
    And I am on the "managedab" "activity" page logged in as "robin"
    And I activate the SmoothLingua tab "B" with "pointer"
    And I should see "B material"
    And I press "Practice B"
    And I set the field "Branch question" to "Draft under old role"
    And I remember the authorised SmoothLingua card, file and selection URLs for "B"
    And I activate the SmoothLingua tab "A" with "pointer"
    And I should see "A material"
    And the SmoothLingua display QA provider changes "<fact>" for "robin"
    When I activate the SmoothLingua tab "B" with "pointer"
    Then the display QA provider record for assignment B should still have its bookmarked ID
    And the SmoothLingua <comparison> should match a fresh authorised GET
    And the branch B material should be "<access>" in the SmoothLingua fragment and player
    And no SmoothLingua field should contain "Draft under old role"

    Examples:
      | fact                                         | access  | comparison                            |
      | change only personal role on assignment B    | present | selection, personal role and partners |
      | replace partner on assignment B              | present | selection, personal role and partners |
      | remove Robin from the Moodle group used by B | absent  | shared content and denial of B        |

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

  @javascript @sl_managed_native
  Scenario: Capability loss removes both navigation controls and offers a working exit
    Given I am on the "Cedar fieldwork" "smoothlingua activity" page logged in as "robin"
    And I choose the SmoothLingua composition "Pair B"
    And I bookmark the current SmoothLingua branch resources
    And Moodle prohibits "view" for role "student" in SmoothLingua lesson "Cedar fieldwork"
    When I activate SmoothLingua composition "Pair A" with "pointer"
    Then the SmoothLingua protected content, lesson heading and both lesson navigations should be unavailable
    And the bookmarked SmoothLingua branch resources should be denied
    And I click on "Go to contents" "link" in the "[data-sl-exit]" "css_element"
    And the url should match "/course/view\.php\?id=[0-9]+"
    And I should see "Course Cedar"

  # Waiting and failure are injected by the retired provider. Native roster invalidation is covered here and in P5.
  @javascript @sl_legacy_assignment_provider
  Scenario Outline: A bound provider reports waiting or failure and returns only common materials
    Given the following config values are set as admin:
      | assignmentsprovider | local_smoothlingua_displayqa | mod_smoothlingua |
      | speakingprovider    | local_smoothlingua_displayqa | mod_smoothlingua |
      | meetingprovider     | local_smoothlingua_displayqa | mod_smoothlingua |
      | reviewprovider      | local_smoothlingua_displayqa | mod_smoothlingua |
    And the SmoothLingua managed A/B lesson is published as "Managed lesson" in course "CEDAR" for "robin"
    And I am on the "managedab" "activity" page logged in as "robin"
    And I activate the SmoothLingua tab "B" with "pointer"
    And I should see "B material"
    And I remember the authorised SmoothLingua card, file and selection URLs for "B"
    And the SmoothLingua display QA provider changes "<fact>" for "robin"
    When I activate the SmoothLingua tab "A" with "pointer"
    Then the current SmoothLingua assignment state should read "<state>"
    And I should see "Common input"
    And "//*[normalize-space(text())='A material' or normalize-space(text())='B material']" "xpath_element" should not exist
    And the remembered SmoothLingua card, file and selection should deny B to the current learner
    And the SmoothLingua display QA provider changes "restore both assignments" for "robin"
    And I am on the "managedab" "activity" page
    And I activate the SmoothLingua tab "B" with "pointer"
    And I should see "B material"

    Examples:
      | fact                              | state   |
      | report confirmed waiting          | waiting |
      | fail the bound assignment service | error   |

  @sl_managed_native
  Scenario: Without JavaScript each managed selection is an ordinary authorised page read
    Given I am on the "Cedar fieldwork" "smoothlingua activity" page logged in as "robin"
    Then "//a[normalize-space(.)='Pair B' and contains(@href,'view.php') and contains(@href,'assignment=')]" "xpath_element" should exist
    When I choose the SmoothLingua composition "Pair B"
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
    And "//button[@role='tab' and normalize-space(.)='North' and @tabindex='0']" "xpath_element" should exist
    And "[data-sl-lesson] [role='tab'][aria-selected='true']" "css_element" should not exist
    And I observe the SmoothLingua managed Fragment requests on this page
    When I press "South"
    Then I should see "South field work"
    And I set the focus on the "South" "button"
    And I press the home key
    And I should see "North field work"
    And I should not see "South field work"
    And the SmoothLingua tabs should have made no managed Fragment request

  # The old provider fabricates external destinations. P4 covers admission without an external speaking owner.
  @javascript @sl_legacy_assignment_provider
  Scenario Outline: Losing one external destination preserves independently authorised actions
    Given the following config values are set as admin:
      | assignmentsprovider | local_smoothlingua_displayqa | mod_smoothlingua |
      | speakingprovider    | local_smoothlingua_displayqa | mod_smoothlingua |
      | meetingprovider     | local_smoothlingua_displayqa | mod_smoothlingua |
      | reviewprovider      | local_smoothlingua_displayqa | mod_smoothlingua |
    And the SmoothLingua managed A/B lesson is published as "Managed lesson" in course "CEDAR" for "robin"
    And I am on the "managedab" "activity" page logged in as "robin"
    And I activate the SmoothLingua tab "B" with "pointer"
    And I should see "B material"
    And I should see "Show in chat: Jay Finch"
    And I should see "Open meeting: Jay Finch"
    And "View peer review" "link" should exist
    And "View teacher review" "link" should exist
    And I remember the SmoothLingua destination "<lost>" from the current page
    And the SmoothLingua display QA provider changes "<fact>" for "robin"
    When I activate the SmoothLingua tab "B" with "pointer"
    Then "<lost>" "link" should not exist
    And "<other>" "link" should be visible
    And the SmoothLingua personal speaking and review statuses should match a fresh authorised GET
    And the bookmarked SmoothLingua destination should deny its old content in the learner session
    And the SmoothLingua destination "<other>" should open its existing authorised record

    Examples:
      | fact                       | lost                    | other                   |
      | revoke meeting destination | Open meeting: Jay Finch | Show in chat: Jay Finch |
      | revoke chat destination    | Show in chat: Jay Finch | Open meeting: Jay Finch |
      | revoke teacher review link | View teacher review     | View peer review        |
      | revoke peer review link    | View peer review        | View teacher review     |

  # This is a provider-based media lifecycle case. It stays outside the text-only assignment run.
  @javascript @sl_legacy_assignment_provider
  Scenario Outline: Revocation strips the original media tag before a delayed Moodle Video.js setup
    Given the following config values are set as admin:
      | assignmentsprovider | local_smoothlingua_displayqa | mod_smoothlingua |
      | speakingprovider    | local_smoothlingua_displayqa | mod_smoothlingua |
      | meetingprovider     | local_smoothlingua_displayqa | mod_smoothlingua |
      | reviewprovider      | local_smoothlingua_displayqa | mod_smoothlingua |
    And the SmoothLingua managed A/B lesson is published as "Managed lesson" in course "CEDAR" for "robin"
    And I am on the "managedab" "activity" page logged in as "robin"
    And I defer native Video.js setup for the next SmoothLingua branch player
    And I select SmoothLingua "B" and wait for its original media tag to load metadata before Video.js setup
    And I remember the authorised SmoothLingua card, file and selection URLs for "B"
    And the SmoothLingua display QA provider changes "revoke assignment B" for "robin"
    When I activate the SmoothLingua tab "B" with "pointer"
    Then the last SmoothLingua fragment should contain the outcome "denied"
    And the denied SmoothLingua fragment and the entire player DOM should omit the bookmarked B material, work and links
    And the original SmoothLingua media element should retain its Core ID in a hidden inert container
    And the temporary SmoothLingua media container should have no text or actions and its tag should have preload none
    And the original SmoothLingua media element should be paused with no src, srcObject, poster, sources, tracks or controls
    And the revoked SmoothLingua resource URLs should be absent from new markup, active links and browser history
    # Sample immediately after removal and at setup's next microtask or the 30-second fallback, respectively.
    # A browser can retain the previously authorised read-only currentSrc while networkState is NETWORK_EMPTY.
    When I let the deferred SmoothLingua player reach "<boundary>"
    Then the original SmoothLingua media tag and registered Video.js player should be gone at that boundary
    And the SmoothLingua media trace should show "<setups>" native setups and "<disposals>" player disposals for the original ID
    And the media trace since revocation should show no resumed playback, requests for revoked resources or invalid ID errors
    # Start separate, explicit requests after checking the passive network trace.
    And the remembered SmoothLingua card, file and selection should deny B to the current learner
    And a fresh request for the bookmarked file should return no original bytes, partial content or not-modified response

    Examples:
      | boundary                            | setups | disposals |
      | stock setup before the deadline     | 1      | 1         |
      | 30 seconds with setup still on hold | 0      | 0         |
