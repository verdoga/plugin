@mod @mod_smoothlingua @javascript
Feature: Read, open and play the materials published in a SmoothLingua lesson
  As an enrolled learner
  I want each card, transcript, caption and download to belong to the material I selected
  So that I can read or listen without losing my place in the lesson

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

  # The fixture publishes through Moodle. Node IDs below address this activity's authored node, not a document-wide text match.
  # "listen" is the only passive child card of "listening-practice"; its other child is the editable Observation.
  # "table" and "prose" share the exact title below. "numeric" has title, text and hint "0".
  # A separate untitled download-only file named "Leaf &#65;.bin" supplies its own fallback heading.
  Scenario Outline: An authored title and its content survive opening just that material
    Given the SmoothLingua materials lesson is published as "Material library" in course "CEDAR"
    And I am on the "materials" "activity" page logged in as "robin"
    Then the SmoothLingua heading for node "<node>" should have the exact literal text "<title>"
    And I should read the published SmoothLingua "<content>" structure of node "<node>"
    When I focus the Moodle action menu for SmoothLingua node "<node>"
    And I press the enter key
    And I click on "Show in new tab" "link" in the ".dropdown-menu.show" "css_element"
    And I switch to a second window
    Then "//h3[not(.//em)]" "xpath_element" should exist
    And the SmoothLingua heading for node "<node>" should have the exact literal text "<title>"
    And I should read the published SmoothLingua "<content>" structure of node "<node>"
    And "[data-sl-lesson], [data-sl-page-select], [data-sl-entry='exercise'], audio, video" "css_element" should not exist
    And "[role='main'] input:not([type='hidden']), [role='main'] textarea, [role='main'] a[target='_blank'][href*='card.php']" "css_element" should not exist
    And I should not see "Neighbour marker"

    Examples:
      | node       | title                               | content                  |
      | table      | Unit &#65; / &#x42; / <em>Name</em> | five-column double header |
      | headerless | Everyday words                      | table without headers    |
      | prose      | Unit &#65; / &#x42; / <em>Name</em> | paragraphs and emphasis  |
      | numeric    | 0                                   | zero body and zero hint  |
      | collection | A small collection                  | nested leaves and hints  |
      | leaf-file  | Leaf &#65;.bin                      | named original download  |

  # "table": | H1 || H2 |, | A || B |, ---, | x\|y || <first|second> |. First and last columns are empty.
  # Check thead × 2, five th[scope=col] per row, tbody × 1, five td, two visual lines in td[4],
  # and the table's computed accessible name resolving to its own heading even when two cards share that text.
  # "headerless": two rows containing an escaped literal --- and "0" in one column, no thead or th.
  # "prose": <STRONG>Дом <em>и <u>сад</u></em></STRONG> & дом, blank line, <BR>, <br>,
  # \<em\>буквально\</em\>, Финал. Inspect actual p/strong/em/u/br and literal text in p, including both blank lines.
  # "collection": A with "First hint", nested B (no role) with "Inner hint", C with no hint;
  # outer and inner collections each have their own distinct hint. Check ordered groups and ownership in both documents.

  Scenario: A malformed table and a missing stored transcript leave the rest of the lesson usable
    Given the SmoothLingua materials lesson is published as "Material library" in course "CEDAR"
    And the published SmoothLingua stored file for node "broken-script" role "script" is removed from "Material library"
    And I am on the "materials" "activity" page logged in as "robin"
    Then I should see a local SmoothLingua material error in node "unequal-table" for "Unequal columns"
    And I should see a local SmoothLingua material error in node "broken-script" for "missing.txt"
    And I should read the published SmoothLingua "five-column double header" structure of node "table"
    And I press "Listening practice"
    And I set the field "Observation" to "Still editable"
    And the field "Observation" matches value "Still editable"
    And "Lesson pages" "select" should be visible

  # "listen" is a child media node of "Listening practice". Its sound and the neighbouring video's sidecars
  # both use the names lines.txt and cues.vtt. Bytes, cue text and stored_file item IDs differ by owner.
  # Use an independently generated 12-second PCM audio/wav and Moodle Tiny's real 11-second moodle-logo.mp4.
  # The node's original video name is Эпизод "А" 01.mp4. Source TXT contains a UTF-8 BOM, CRLF and two lines.
  Scenario: Opening a nested audio card keeps the original tab and isolates its own downloads and announcements
    Given the SmoothLingua materials lesson is published as "Material library" in course "CEDAR"
    And I am on the "materials" "activity" page logged in as "robin"
    And I record the SmoothLingua learning state in "Material library"
    And I press "Listening practice"
    And I set the field "Observation" to "My listening draft"
    And I focus the Moodle action menu for SmoothLingua node "listen"
    And I observe the next SmoothLingua material announcement
    When I press the enter key
    Then the open SmoothLingua menu should belong only to node "listen" with actions "Show in new tab,Download media,Download script,Download subtitles,Start from beginning"
    And I should receive one SmoothLingua material announcement for "menu opened" on node "listen"
    And I observe the next SmoothLingua material announcement
    And I press the escape key
    And the Moodle action menu trigger for SmoothLingua node "listen" should have focus
    And I should receive one SmoothLingua material announcement for "menu closed" on node "listen"
    And I press the enter key
    And "a[target='_blank'][rel~='noopener'][href*='/mod/smoothlingua/card.php']" "css_element" should exist in the ".dropdown-menu.show" "css_element"
    And I navigate to "Show in new tab" in the open SmoothLingua menu using the arrow keys
    And I remember the current SmoothLingua lesson window
    And I press the enter key
    And I switch to a second window
    Then I should see "Robin heard the bell."
    And I should see "The next sound was quiet."
    And I should not see "Jay watched the leaves."
    And I should not see "Listening practice"
    And "[data-sl-lesson], [data-sl-page-select], audio, video, [role='main'] textarea" "css_element" should not exist
    And the SmoothLingua heading for node "listen" should have the exact literal text "Bell recording"
    And I focus the Moodle action menu for SmoothLingua node "listen"
    And I observe the next SmoothLingua material announcement
    And I press the enter key
    And the open SmoothLingua menu should belong only to node "listen" with actions "Download media,Download script,Download subtitles"
    And I should receive one SmoothLingua material announcement for "menu opened" on node "listen"
    And the open SmoothLingua downloads for node "listen" should match its stored originals by role, filename and bytes
    And I observe the next SmoothLingua material announcement
    And I press the escape key
    And the Moodle action menu trigger for SmoothLingua node "listen" should have focus
    And I should receive one SmoothLingua material announcement for "menu closed" on node "listen"
    And I return from the material card to the remembered SmoothLingua lesson window
    And the field "Observation" matches value "My listening draft"
    And the Moodle action menu trigger for SmoothLingua node "listen" should have focus
    And the authenticated SmoothLingua document and player data should omit:
      | Unreleased answer text |
      | Private key file.txt   |
    And the SmoothLingua learning state in "Material library" should match the recorded state

  Scenario: An exercise offers its child card and cannot itself be opened as a material
    Given the SmoothLingua materials lesson is published as "Material library" in course "CEDAR"
    And I am on the "materials" "activity" page logged in as "robin"
    And I press "Listening practice"
    Then the only SmoothLingua new-tab card destination in "Listening practice" should open "Bell recording"
    And the direct SmoothLingua card URL for exercise "listening-practice" in "Material library" should deny its exercise content

  Scenario Outline: Menu items follow the selected node's actual attachments and inline support
    Given the SmoothLingua materials lesson is published as "Material library" in course "CEDAR"
    And I am on the "materials" "activity" page logged in as "robin"
    And I press "Listening practice"
    And I open the SmoothLingua material for node "<node>"
    And I focus the Moodle action menu for SmoothLingua node "<node>"
    When I press the enter key
    Then the open SmoothLingua menu should belong only to node "<node>" with actions "<actions>"
    And the open SmoothLingua downloads for node "<node>" should match its stored originals by role, filename and bytes

    Examples:
      | node         | actions                                                                           |
      | video        | Show in new tab,Download media,Download script,Download subtitles,Start from beginning |
      | bare-audio   | Show in new tab,Download media,Start from beginning                               |
      | written      | Show in new tab,Download media,Start from beginning                               |
      | script-audio | Show in new tab,Download media,Download script,Start from beginning               |
      | track-audio  | Show in new tab,Download media,Download subtitles,Start from beginning            |
      | zero-file    | Show in new tab,Download media                                                    |
      | prose        | Show in new tab                                                                   |

  Scenario: A text-only transcript stays attached to its own player and has no synthetic download
    Given the SmoothLingua materials lesson is published as "Material library" in course "CEDAR"
    And I am on the "materials" "activity" page logged in as "robin"
    And I open the SmoothLingua material for node "written"
    When I activate the Script disclosure in SmoothLingua node "written"
    Then I should see "Written directly on this card."
    And I focus the Moodle action menu for SmoothLingua node "written"
    And I press the enter key
    And the open SmoothLingua menu should belong only to node "written" with actions "Show in new tab,Download media,Start from beginning"

  Scenario: The default audio and video disclosures expose their own stock controls
    Given the SmoothLingua materials lesson is published as "Material library" in course "CEDAR"
    And I am on the "materials" "activity" page logged in as "robin"
    And I press "Listening practice"
    Then "//button[@aria-controls and @aria-expanded='true' and normalize-space(.)='Bell recording']" "xpath_element" should exist
    And "//button[@aria-controls and @aria-expanded='false' and normalize-space(.)='Leaf film']" "xpath_element" should exist
    And the SmoothLingua Script for node "listen" should be "collapsed"
    And node "listen" should have one ready Moodle Video.js "audio" with its stock play, seek, volume and subtitle controls
    And I observe the next SmoothLingua material announcement
    When I start playback using the stock player on SmoothLingua node "listen"
    Then I should receive one SmoothLingua material announcement for "playing" on node "listen"
    And I observe the next SmoothLingua material announcement
    And I activate the stock Video.js "pause" control on SmoothLingua node "listen"
    And I should receive one SmoothLingua material announcement for "paused" on node "listen"
    And I observe the next SmoothLingua material announcement
    And I activate the stock Video.js "mute" control on SmoothLingua node "listen"
    And I should receive one SmoothLingua material announcement for "muted" on node "listen"
    And I press "Leaf film"
    And node "video" should have one ready Moodle Video.js "video" with its stock play, seek, volume and subtitle controls
    And the SmoothLingua Script for node "video" should be "collapsed"

  Scenario Outline: The stock Moodle player loads and displays this material's selected subtitle
    Given the following config values are set as admin:
      | media_plugins_sortorder | html5audio,html5video,videojs |
    And the SmoothLingua materials lesson is published as "Material library" in course "CEDAR"
    And I am on the "materials" "activity" page logged in as "robin"
    And I press "Listening practice"
    And I open the SmoothLingua material for node "<node>"
    And node "<node>" should have one ready Moodle Video.js "<kind>" with its stock play, seek, volume and subtitle controls
    And the SmoothLingua Script for node "<node>" should be "collapsed"
    And I activate the Script disclosure in SmoothLingua node "<node>"
    And I should see "<script>"
    When I select the attached subtitles using the stock Video.js menu on SmoothLingua node "<node>"
    Then the selected track of SmoothLingua node "<node>" should load its published VTT and display "<cue>" at 3 seconds
    And I turn subtitles off using the stock Video.js menu on SmoothLingua node "<node>"
    And the stock subtitle display of SmoothLingua node "<node>" should omit "<cue>" at 3 seconds
    And the SmoothLingua Script for node "<node>" should be "expanded"

    Examples:
      | node   | kind  | script                    | cue             |
      | listen | audio | Robin heard the bell.     | Bell at three.  |
      | video  | video | Jay watched the leaves.   | Leaf at three.  |

  Scenario Outline: Approved native media still plays when Moodle Video.js is disabled or declines the extension
    Given the following config values are set as admin:
      | media_plugins_sortorder | <players> |
    And the following config values are set as admin:
      | audioextensions         | <audioext>  | media_videojs |
      | videoextensions         | <videoext>  | media_videojs |
    And the SmoothLingua materials lesson is published as "Material library" in course "CEDAR"
    And I am on the "materials" "activity" page logged in as "robin"
    And I press "Listening practice"
    And I open the SmoothLingua material for node "<node>"
    Then node "<node>" should have one native "<kind>" with controls and its own authorised source and subtitle track
    And I activate the Script disclosure in SmoothLingua node "<node>"
    And I pause SmoothLingua node "<node>" at 5 seconds
    And I focus the Moodle action menu for SmoothLingua node "<node>"
    And I press the enter key
    And I observe the next SmoothLingua material announcement
    When I click on "Start from beginning" "link" in the ".dropdown-menu.show" "css_element"
    Then SmoothLingua node "<node>" should have started playing from zero
    And I should receive one SmoothLingua material announcement for "started from beginning" on node "<node>"
    And the Moodle action menu trigger for SmoothLingua node "<node>" should have focus
    And the SmoothLingua Script for node "<node>" should be "expanded"

    Examples:
      | node   | kind  | players               | audioext   | videoext   |
      | listen | audio | html5audio,html5video | html_audio | html_video |
      | video  | video | html5audio,html5video | html_audio | html_video |
      | listen | audio | videojs               | .mp3       | html_video |
      | video  | video | videojs               | html_audio | .webm      |

  # The WebDriver observer reads actual media events, clock samples and the active live region in this document.
  # From the requested click until playback settles, require a playing event at the start (within scheduler tolerance),
  # followed by increasing time. One final, nonempty mutation must name the action and current material where applicable.
  # A single final text sample cannot detect duplicate announcements. Sample again through timeupdate after playback settles.
  Scenario: Home seeks on the paused stock slider while Start plays and closing the parent preserves the position
    Given the SmoothLingua materials lesson is published as "Material library" in course "CEDAR"
    And I am on the "materials" "activity" page logged in as "robin"
    And I press "Listening practice"
    And node "listen" should have one ready Moodle Video.js "audio" with its stock play, seek, volume and subtitle controls
    And I activate the Script disclosure in SmoothLingua node "listen"
    And I pause SmoothLingua node "listen" at 5 seconds
    When I press Home on the stock Video.js seek slider of SmoothLingua node "listen"
    Then SmoothLingua node "listen" should be paused at zero
    And I pause SmoothLingua node "listen" at 5 seconds
    And I focus the Moodle action menu for SmoothLingua node "listen"
    And I press the enter key
    And I observe the next SmoothLingua material announcement
    And I click on "Start from beginning" "link" in the ".dropdown-menu.show" "css_element"
    And SmoothLingua node "listen" should have started playing from zero
    And I should receive one SmoothLingua material announcement for "started from beginning" on node "listen"
    And the Moodle action menu trigger for SmoothLingua node "listen" should have focus
    And I observe the next SmoothLingua material announcement
    And I press "Listening practice"
    And SmoothLingua node "listen" should stop advancing and keep its volume
    And I should receive one SmoothLingua material announcement for "closed with playback paused" on node "listening-practice"
    And the focused element is "Listening practice" "button"
    And I press "Listening practice"
    And SmoothLingua node "listen" should remain paused at the preserved position and volume
    And the SmoothLingua Script for node "listen" should be "expanded"

  Scenario: A free branch change pauses its own audio and restores the open transcript on return
    Given the SmoothLingua materials lesson is published as "Material library" in course "CEDAR"
    And I am on the "materials" "activity" page logged in as "robin"
    And I press "North"
    And I activate the Script disclosure in SmoothLingua node "north-audio"
    And I start playback using the stock player on SmoothLingua node "north-audio"
    And I observe the next SmoothLingua material announcement
    When I press "South"
    Then SmoothLingua node "north-audio" should stop advancing and keep its volume
    And I should receive one SmoothLingua material announcement for "variant selected with playback paused" on node "south"
    And the focused element is "South" "button"
    And I press "North"
    And SmoothLingua node "north-audio" should remain paused at the preserved position and volume
    And the SmoothLingua Script for node "north-audio" should be "expanded"

  Scenario: Filtering a completed exercise pauses the playing child and keeps the Script disclosure
    Given the SmoothLingua materials lesson is published as "Material library" in course "CEDAR"
    And the following SmoothLingua exercise attempts exist in "Material library":
      | username | exercise           | completed | peerreviewed | teacherreviewed |
      | robin    | listening-practice | 1         | 0            | 0               |
    And I am on the "materials" "activity" page logged in as "robin"
    And I press "Listening practice"
    And I activate the Script disclosure in SmoothLingua node "listen"
    And I start playback using the stock player on SmoothLingua node "listen"
    And I observe the next SmoothLingua material announcement
    When I set the field "Hide completed" to "1"
    Then SmoothLingua node "listen" should stop advancing and keep its volume
    And I should receive one SmoothLingua material announcement for "filter enabled with playback paused" on node "listening-practice"
    And the focused element is "Hide completed" "checkbox"
    And I set the field "Hide completed" to "0"
    And SmoothLingua node "listen" should remain paused at the preserved position and volume
    And the SmoothLingua Script for node "listen" should be "expanded"

  Scenario: A decoder failure stays on the damaged audio while a neighbouring player still works
    Given the SmoothLingua materials lesson is published as "Material library" in course "CEDAR"
    And I am on the "materials" "activity" page logged in as "robin"
    And I open the SmoothLingua material for node "damaged-audio"
    Then I should see a local SmoothLingua material error in node "damaged-audio" for "Damaged sound.wav"
    And I press "Listening practice"
    And I start playback using the stock player on SmoothLingua node "listen"
    And I activate the Script disclosure in SmoothLingua node "listen"
    And I should see "Robin heard the bell."
    And I focus the Moodle action menu for SmoothLingua node "listen"
    And I press the enter key
    And the open SmoothLingua downloads for node "listen" should match its stored originals by role, filename and bytes

  Scenario: A selected subtitle file that disappears does not silence the player or remove its transcript
    Given the SmoothLingua materials lesson is published as "Material library" in course "CEDAR"
    And I log in as "robin"
    And I block the initial subtitle download for SmoothLingua node "video" in "Material library"
    And I am on the "materials" "activity" page
    And I open the SmoothLingua material for node "video"
    And node "video" should have one ready Moodle Video.js "video" with its stock play, seek, volume and subtitle controls
    And the published subtitle track for SmoothLingua node "video" should start disabled without loaded cues
    And the published SmoothLingua stored file for node "video" role "subtitles" is removed from "Material library"
    And I release the initial SmoothLingua subtitle download block
    When I select the attached subtitles using the stock Video.js menu on SmoothLingua node "video"
    Then the selected subtitle request for SmoothLingua node "video" should receive a file-not-found response
    And I should see a local SmoothLingua material error in node "video" for "cues.vtt"
    And I start playback using the stock player on SmoothLingua node "video"
    And I activate the Script disclosure in SmoothLingua node "video"
    And I should see "Jay watched the leaves."
    And I should read the published SmoothLingua "five-column double header" structure of node "table"

  Scenario: Switching from a playing managed branch disposes its registered player and returning creates a paused player
    Given the following config values are set as admin:
      | assignmentsprovider | local_smoothlingua_displayqa | mod_smoothlingua |
    And the SmoothLingua managed A/B lesson is published as "Managed lesson" in course "CEDAR" for "robin"
    And I am on the "managedab" "activity" page logged in as "robin"
    And I activate the SmoothLingua tab "B" with "pointer"
    And I should see "B material"
    And I start playback using the stock player in SmoothLingua managed branch "B"
    And I observe the next SmoothLingua material announcement
    When I activate the SmoothLingua tab "A" with "pointer"
    Then I should see "A material"
    And the remembered SmoothLingua branch player should be disposed with no further playback
    And I should receive one SmoothLingua material announcement for "variant selected with playback paused" on node "A"
    And the focused element is "//*[@data-sl-lesson]//*[@data-sl-variant]//a[@data-sl-tab and normalize-space(.)='A']" "xpath_element"
    And I activate the SmoothLingua tab "B" with "pointer"
    And I should see "B material"
    And the replacement stock player in SmoothLingua managed branch "B" should be ready and paused

  # Hold the genuine Core loader after it captured the media ID, without replacing the player constructor,
  # simulating a setup event or inserting a second tag. Record requests before removal and before explicit ACL probes.
  Scenario: Replacing a revoked managed panel frees the late stock player without a new request to its old resources
    Given the following config values are set as admin:
      | assignmentsprovider | local_smoothlingua_displayqa | mod_smoothlingua |
    And the SmoothLingua managed A/B lesson is published as "Managed lesson" in course "CEDAR" for "robin"
    And I am on the "managedab" "activity" page logged in as "robin"
    And I defer native Video.js setup for the next SmoothLingua branch player
    And I select SmoothLingua "B" and wait for its original media tag to load metadata before Video.js setup
    And I remember the authorised SmoothLingua card, file and selection URLs for "B"
    And the SmoothLingua display QA provider changes "revoke assignment B" for "robin"
    When I activate the SmoothLingua tab "B" with "pointer"
    Then the last SmoothLingua fragment should contain the outcome "denied"
    And the original SmoothLingua media element should retain its Core ID in a hidden inert container
    And the temporary SmoothLingua media container should have no text or actions and its tag should have preload none
    And the original SmoothLingua media element should be paused with no src, srcObject, poster, sources, tracks or controls
    And the revoked SmoothLingua resource URLs should be absent from new markup, active links and browser history
    # A previously authorised URL can still be the original tag's read-only currentSrc, including at NETWORK_EMPTY.
    When I let the deferred SmoothLingua player reach "stock setup before the deadline"
    Then the original SmoothLingua media tag and registered Video.js player should be gone at that boundary
    And the SmoothLingua media trace should show "1" native setups and "1" player disposals for the original ID
    And the media trace since revocation should show no resumed playback, requests for revoked resources or invalid ID errors
    And a fresh request for the bookmarked file should return no original bytes, partial content or not-modified response
