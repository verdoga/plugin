@mod @mod_smoothlingua
Feature: Read the currently assigned SmoothLingua variant
  As an enrolled learner with two assignments
  I want to switch between the materials I can currently read
  So that I can keep working on the common exercises during this visit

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
      | jay      | Jay       | Finch    | jay@example.com   | en   |
    And the following "courses" exist:
      | fullname     | shortname | format |
      | Course Cedar | CEDAR     | topics |
    And the following "course enrolments" exist:
      | user  | course | role    |
      | robin | CEDAR  | student |
      | wren  | CEDAR  | student |
      | jay   | CEDAR  | student |
    And the following config values are set as admin:
      | assignmentsprovider | local_smoothlingua_displayqa | mod_smoothlingua |
      | speakingprovider    | local_smoothlingua_displayqa | mod_smoothlingua |
      | meetingprovider     | local_smoothlingua_displayqa | mod_smoothlingua |
      | reviewprovider      | local_smoothlingua_displayqa | mod_smoothlingua |
    And the SmoothLingua managed A/B lesson is published as "Managed lesson" in course "CEDAR" for "robin"

  @javascript
  Scenario: Returning to the same assignment restores local work and keeps the common nodes mounted
    Given I am on the "managedab" "activity" page logged in as "robin"
    And I record the SmoothLingua learning state in "Managed lesson"
    And I start observing SmoothLingua managed reads
    And I activate the SmoothLingua tab "A" with "pointer"
    And I should see "A material"
    And I press "Common input"
    And I set the field "Common question" to "Local only"
    And I press "Common hint"
    And I remember the SmoothLingua common question and disclosure nodes
    And I press "Practice A"
    And I set the field "Branch question" to "Draft in A"
    And I place the SmoothLingua ordering item "Oak" in "Canopy"
    When I activate the SmoothLingua tab "B" with "pointer"
    Then I should see "B material"
    And the SmoothLingua common question and disclosure should be the remembered DOM nodes
    And the field "Common question" matches value "Local only"
    And I should see "Common hint body"
    And I press "Practice B"
    And the field "Branch question" matches value ""
    And I set the field "Branch question" to "Draft in B"
    And I activate the SmoothLingua tab "A" with "pointer"
    And the field "Branch question" matches value "Draft in A"
    And the SmoothLingua ordering item "Oak" should be in "Canopy"
    And the SmoothLingua common question and disclosure should be the remembered DOM nodes
    And I should see "Common hint body"
    And the field "Common question" matches value "Local only"
    And the managed reads and persistent browser storage should omit these SmoothLingua drafts:
      | Local only |
      | Draft in A |
      | Draft in B |
    And I reload the page
    And I should see "A material"
    And I press "Common input"
    And the field "Common question" matches value ""
    And I press "Recorded work"
    And the field "Recorded question" matches value "Recorded"
    And I press "Practice A"
    And the field "Branch question" matches value ""
    And the SmoothLingua ordering item "Oak" should be in "Unassigned"
    And the SmoothLingua learning state in "Managed lesson" should match the recorded state

  @javascript
  Scenario: A released older response cannot change the later selection or announce it
    Given I am on the "managedab" "activity" page logged in as "robin"
    And I activate the SmoothLingua tab "A" with "pointer"
    And I should see "A material"
    # Hold the genuine authorised B response after HTTP evaluation. Drive both clicks without Behat's idle wait.
    When I select SmoothLingua "B" and select "A" before releasing the first fragment response
    Then the pending SmoothLingua selection should have hidden its panel and kept both tabs operable
    And the SmoothLingua browser trace should contain these managed read results in delivery order:
      | requested | accepted | content updates | final notices |
      | A         | yes      | 1               | 1             |
      | B         | no       | 0               | 0             |
    And releasing the stale SmoothLingua response should preserve the recorded DOM, focus, menu, route and history
    And I should see "A material"
    And "//*[@data-sl-variant]//a[@role='tab' and @aria-selected='true' and @tabindex='0' and normalize-space(.)='A']" "xpath_element" should exist
    And "//*[normalize-space(text())='B material']" "xpath_element" should not exist
    And I reload the page
    And I should see "A material"

  @javascript
  Scenario: A progress change on another page updates both navigation regions together
    Given I am on the "managedab" "activity" page logged in as "robin"
    And I click on "Close block drawer" "button"
    And "Open block drawer" "button" should be visible
    And I click on "Open block drawer" "button"
    And I activate the SmoothLingua tab "A" with "pointer"
    And I press "Common input"
    And I set the field "Common question" to "Local only"
    And I remember the SmoothLingua common question and disclosure nodes
    And I should see "0 of 2 practice pages completed" in the "[data-sl-page-select]" "css_element"
    And I should see "0 of 2 practice pages completed" in the ".block_smoothlingua_toc" "css_element"
    And the existing SmoothLingua work on "Later practice" in "Managed lesson" is marked completed for "robin"
    And I start observing SmoothLingua managed reads
    When I activate the SmoothLingua tab "B" with "pointer"
    Then I should see "B material"
    And the SmoothLingua common question and disclosure should be the remembered DOM nodes
    And the field "Common question" matches value "Local only"
    And I should see "1 of 2 practice pages completed" in the "[data-sl-page-select]" "css_element"
    And I should see "1 of 2 practice pages completed" in the ".block_smoothlingua_toc" "css_element"
    And "//select[@name='jump']/option[normalize-space(.)='Later practice (Completed)']" "xpath_element" should exist
    And I should see "Completed" in the "Later practice" "link"
    And both SmoothLingua navigation controls should point to the current canonical selection
    And the SmoothLingua browser trace should contain these managed read results in delivery order:
      | requested | accepted | content updates | final notices |
      | B         | yes      | 1               | 1             |

  @javascript
  Scenario Outline: An explicit repeat selection removes a revoked branch and keeps confirmed common content
    Given I am on the "managedab" "activity" page logged in as "robin"
    And I activate the SmoothLingua tab "B" with "pointer"
    And I should see "B material"
    And I remember the authorised SmoothLingua card, file and selection URLs for "B"
    And I press "Common input"
    And I set the field "Common question" to "Local only"
    And I press "Common hint"
    And I remember the SmoothLingua common question and disclosure nodes
    And the SmoothLingua display QA provider changes "revoke assignment B" for "robin"
    And I start observing SmoothLingua managed reads
    When I activate the SmoothLingua tab "B" with "<input>"
    Then the last SmoothLingua fragment should contain the outcome "denied"
    And the denied SmoothLingua fragment and the entire player DOM should omit the bookmarked B material, work and links
    And the SmoothLingua common question and disclosure should be the remembered DOM nodes
    And the field "Common question" matches value "Local only"
    And I should see "Common hint body"
    And the revoked B body should never have been made visible during the repeat selection
    And "//*[@data-sl-variant]//a[normalize-space(.)='A']" "xpath_element" should be visible
    And "//*[@data-sl-variant]//a[normalize-space(.)='B']" "xpath_element" should not exist
    And both SmoothLingua navigation controls should point to the current canonical selection
    And the remembered SmoothLingua card, file and selection should deny B to the current learner
    And I activate the SmoothLingua tab "A" with "pointer"
    And I should see "A material"

    Examples:
      | input   |
      | pointer |
      | Enter   |

  @javascript
  Scenario Outline: Changing a personal assignment under the same ID invalidates a previous branch draft
    Given I am on the "managedab" "activity" page logged in as "robin"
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

  @javascript
  Scenario: The denied view remains unchanged after a learner loses assignment B
    Given I am on the "managedab" "activity" page logged in as "robin"
    And I activate the SmoothLingua tab "B" with "pointer"
    And I should see "B material"
    And I remember the authorised SmoothLingua card, file and selection URLs for "B"
    And I start observing SmoothLingua managed reads
    And I activate the SmoothLingua tab "A" with "pointer"
    And I should see "A material"
    And the SmoothLingua display QA provider changes "revoke assignment B" for "robin"
    When I activate the SmoothLingua tab "B" with "pointer"
    Then the SmoothLingua browser trace should contain these managed read results in delivery order:
      | requested | accepted | content updates | final notices |
      | A         | yes      | 1               | 1             |
      | B         | denied   | 1               | 1             |
    And the denied SmoothLingua view should remain unchanged after its native requests settle
    And the denied SmoothLingua fragment and the entire player DOM should omit the bookmarked B material, work and links
    And the remembered SmoothLingua card, file and selection should deny B to the current learner

  @javascript
  Scenario: Reassigning the common field to a different owner requires a fresh authorised page
    Given I am on the "managedab" "activity" page logged in as "robin"
    And I activate the SmoothLingua tab "A" with "pointer"
    And I should see "A material"
    And I press "Common input"
    And I set the field "Common question" to "Draft from former owner"
    And the next SmoothLingua publication in "Managed lesson" moves the common question to a different exercise
    And I record the SmoothLingua learning state in "Managed lesson"
    And I observe the next SmoothLingua refresh across navigation
    When I activate the SmoothLingua tab "B" with "pointer"
    Then the native SmoothLingua refresh should have opened a fresh lesson document
    And the SmoothLingua selection, personal role and partners should match a fresh authorised GET
    And I press "New field owner"
    And the field "Common question" matches value ""
    And no SmoothLingua field should contain "Draft from former owner"
    And the SmoothLingua learning state in "Managed lesson" should match the recorded state

  @javascript
  Scenario: Capability loss removes both navigation controls and offers a working exit
    Given I am on the "managedab" "activity" page logged in as "robin"
    And I activate the SmoothLingua tab "B" with "pointer"
    And I should see "B material"
    And I remember the authorised SmoothLingua card, file and selection URLs for "B"
    And the following "permission overrides" exist:
      | capability            | permission | role    | contextlevel    | reference |
      | mod/smoothlingua:view | Prohibit   | student | Activity module | managedab |
    When I activate the SmoothLingua tab "A" with "pointer"
    Then the SmoothLingua protected content, lesson heading and both lesson navigations should be unavailable
    And the remembered SmoothLingua card, file and selection should deny B to the current learner
    And I click on "Go to contents" "link" in the "[data-sl-exit]" "css_element"
    And the url should match "/course/view\.php\?id=[0-9]+"
    And I should see "Course Cedar"

  @javascript
  Scenario Outline: A bound provider reports waiting or failure and returns only common materials
    Given I am on the "managedab" "activity" page logged in as "robin"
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

  Scenario: Without JavaScript each managed selection is an ordinary authorised page read
    Given I am on the "managedab" "activity" page logged in as "robin"
    And "//*[@data-sl-variant]//a[normalize-space(.)='B' and contains(@href,'view.php') and contains(@href,'variant=')]" "xpath_element" should exist
    When I click on "//*[@data-sl-variant]//a[normalize-space(.)='B']" "xpath_element"
    Then I should see "B material"
    And "//*[@data-sl-variant]//a[normalize-space(.)='B' and @aria-current='true']" "xpath_element" should exist
    And "//*[normalize-space(text())='A material']" "xpath_element" should not exist
    And I remember the authorised SmoothLingua card, file and selection URLs for "B"
    And I click on "//*[@data-sl-variant]//a[normalize-space(.)='A']" "xpath_element"
    And I should see "A material"
    And the SmoothLingua display QA provider changes "revoke assignment B" for "robin"
    And the remembered SmoothLingua card, file and selection should deny B to the current learner
    And I reload the page
    And I should see "A material"

  @javascript
  Scenario: Without an assignment binding the authored variants work locally
    Given the following config values are set as admin:
      | assignmentsprovider | | mod_smoothlingua |
    And I am on the "managedab" "activity" page logged in as "robin"
    And "//button[@role='tab' and normalize-space(.)='A' and @tabindex='0']" "xpath_element" should exist
    And "[data-sl-lesson] [role='tab'][aria-selected='true']" "css_element" should not exist
    And I start observing SmoothLingua managed reads
    When I press "B"
    Then I should see "B material"
    And I set the focus on the "B" "button"
    And I press the home key
    And I should see "A material"
    And I should not see "B material"
    And there should be no SmoothLingua managed read requests

  @javascript
  Scenario Outline: Losing one external destination preserves independently authorised actions
    Given I am on the "managedab" "activity" page logged in as "robin"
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

  @javascript
  Scenario Outline: Revocation strips the original media tag before a delayed Moodle Video.js setup
    Given I am on the "managedab" "activity" page logged in as "robin"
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
