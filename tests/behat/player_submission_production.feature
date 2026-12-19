@mod_smoothlingua @mod_smoothlingua_submission @mod_smoothlingua_production @javascript
Feature: Submission on the independently imported original SmoothLingua packages

  Background:
    Given the following "users" exist:
      | username | firstname | lastname |
      | robin    | Robin     | Reed     |

  @b04 @unit2
  Scenario Outline: Unit 2 accepts independent alternatives at both addresses of the original seven-gap node
    Given the following "courses" exist:
      | fullname            | shortname | format |
      | Cambridge Empower A1 | PROD      | topics |
    And the following "course enrolments" exist:
      | user  | course | role    |
      | robin | PROD   | student |
    And the SmoothLingua submission archive "unit2" is imported into course "PROD"
    And I am on the "PROD" "course" page logged in as "robin"
    And I open the mapped SmoothLingua production page
    And I open mapped SmoothLingua production work "owner"
    Then the mapped SmoothLingua production phrase should contain its seven original inline fields
    When I enter mapped SmoothLingua production answers "<case>"
    And I activate "Done" in mapped SmoothLingua production work "owner"
    Then mapped SmoothLingua production work "owner" should show the score "<score>"
    And mapped SmoothLingua production work "owner" should be completed
    And the mapped SmoothLingua production gaps "4" and "5" should show "<mark>" and "Correct"
    And the mapped SmoothLingua production gap "6" should show "Correct"
    And the mapped SmoothLingua production gaps should retain "<case>" with mark "<mark>" at gap 4
    And the mapped SmoothLingua production node should have saved "<correct>" of "7" checked units for "robin"
    When I reload the page
    And I open mapped SmoothLingua production work "owner"
    Then the mapped SmoothLingua production gaps "4" and "5" should show "<mark>" and "Correct"
    And the mapped SmoothLingua production gap "6" should show "Correct"
    And the mapped SmoothLingua production gaps should retain "<case>" with mark "<mark>" at gap 4
    And mapped SmoothLingua production work "owner" should show the score "<score>"
    And mapped SmoothLingua production work "owner" should be completed

    Examples:
      | case      | mark      | correct | score                   |
      | ff        | Correct   | 7       | 7 of 7 correct (100.00%) |
      | fz        | Correct   | 7       | 7 of 7 correct (100.00%) |
      | zf        | Correct   | 7       | 7 of 7 correct (100.00%) |
      | zz        | Correct   | 7       | 7 of 7 correct (100.00%) |
      | missing   | Missing   | 6       | 6 of 7 correct (85.71%)  |
      | incorrect | Incorrect | 6       | 6 of 7 correct (85.71%)  |

  @b11 @testunit
  Scenario: Test unit restores a saved free textarea with line breaks and its author default on Redo
    Given the following "courses" exist:
      | fullname  | shortname | format |
      | Test unit | PROD      | topics |
    And the following "course enrolments" exist:
      | user  | course | role    |
      | robin | PROD   | student |
    And the SmoothLingua submission archive "testunit" is imported into course "PROD"
    And I am on the "PROD" "course" page logged in as "robin"
    And I choose the Moodle plain text editor in my user preferences
    And I open the mapped SmoothLingua production page
    And I open mapped SmoothLingua production work "owner"
    Then the mapped SmoothLingua production textarea should contain "original"
    And the mapped SmoothLingua production textarea should be editable without marks and contain "original"
    When I enter mapped SmoothLingua production answers "submitted"
    And I activate "Done" in mapped SmoothLingua production work "owner"
    Then mapped SmoothLingua production work "owner" should be completed
    And mapped SmoothLingua production work "owner" should have no score
    And the mapped SmoothLingua production textarea should be read-only without marks and contain "submitted"
    And the mapped SmoothLingua production node should have an accepted ungraded response for "robin"
    When I reload the page
    And I open mapped SmoothLingua production work "owner"
    Then the mapped SmoothLingua production textarea should contain "submitted"
    And the mapped SmoothLingua production textarea should be read-only without marks and contain "submitted"
    And mapped SmoothLingua production work "owner" should be completed
    And mapped SmoothLingua production work "owner" should have no score
    When I activate "Redo" in mapped SmoothLingua production work "owner"
    Then the mapped SmoothLingua production textarea should contain "original"
    And the mapped SmoothLingua production textarea should be editable without marks and contain "original"

  @b36 @unit10
  Scenario: Unit 10 restores named group placements and keeps speaking outside local submission
    Given the following "courses" exist:
      | fullname            | shortname | format |
      | Cambridge Empower A1 | PROD      | topics |
    And the following "course enrolments" exist:
      | user  | course | role    |
      | robin | PROD   | student |
    And the SmoothLingua submission archive "unit10" is imported into course "PROD"
    And I am on the "PROD" "course" page logged in as "robin"
    And I open the mapped SmoothLingua production page
    And I open mapped SmoothLingua production work "owner"
    And the mapped SmoothLingua production ordering should have its original named positions
    When I enter mapped SmoothLingua production answers "placements"
    And I activate "Done" in mapped SmoothLingua production work "owner"
    Then mapped SmoothLingua production work "owner" should show the score "11 of 11 correct (100.00%)"
    And mapped SmoothLingua production work "owner" should be completed
    And the mapped SmoothLingua production ordering should show its saved group order
    And the mapped SmoothLingua production node should have saved "11" of "11" checked units for "robin"
    When I reload the page
    And I open mapped SmoothLingua production work "owner"
    Then the mapped SmoothLingua production ordering should show its saved group order
    And mapped SmoothLingua production work "owner" should show the score "11 of 11 correct (100.00%)"
    And mapped SmoothLingua production work "owner" should be completed
    When I open mapped SmoothLingua production work "stepowner"
    Then the mapped SmoothLingua speaking exercise should offer no local Done controls
    And SmoothLingua has "1" submitted attempts for "robin" in activity "0U4W"

  @sl_d01
  Scenario Outline: The original Unit 2 ZIP keeps accepted checked work isolated by learner and course module
    Given the following "courses" exist:
      | fullname             | shortname | format |
      | Cambridge Empower A1 | PROD      | topics |
      | Independent copy     | COPY      | topics |
    And the following "users" exist:
      | username | firstname | lastname |
      | wren     | Wren      | Wood     |
    And the following "course enrolments" exist:
      | user  | course | role    |
      | robin | PROD   | student |
      | wren  | PROD   | student |
      | robin | COPY   | student |
    And the SmoothLingua submission archive "unit2" is imported into course "PROD"
    And the test user "robin" has Moodle profile language "<lang>"
    And I log in as "robin"
    And I save my SmoothLingua profile navigation as "<mode>" through Moodle preferences
    And I open the mapped SmoothLingua production page
    And I open mapped SmoothLingua production work "owner"
    Then the SmoothLingua document language should be "<lang>"
    And mapped SmoothLingua production work "owner" should have perfect result "none" for "<redo>"
    When I enter mapped SmoothLingua production answers "fz"
    And I activate "<done>" in mapped SmoothLingua production work "owner"
    Then mapped SmoothLingua production work "owner" should show the score "<score>"
    And mapped SmoothLingua production work "owner" should have perfect result "<perfect>" for "<redo>"
    And the mapped SmoothLingua production node should have saved "7" of "7" checked units for "robin"
    When I log out
    And I log in as "wren"
    And I open the mapped SmoothLingua production page
    And I open mapped SmoothLingua production work "owner"
    Then mapped SmoothLingua production work "owner" should have perfect result "none" for "Redo"
    And the mapped SmoothLingua production phrase should contain its seven original inline fields
    When I log out
    And I log in as "robin"
    And I open the mapped SmoothLingua production page
    And I open mapped SmoothLingua production work "owner"
    Then mapped SmoothLingua production work "owner" should have perfect result "<perfect>" for "<redo>"
    When the SmoothLingua submission archive "unit2" is imported into course "COPY"
    And I open the mapped SmoothLingua production page
    And I open mapped SmoothLingua production work "owner"
    Then mapped SmoothLingua production work "owner" should have perfect result "none" for "<redo>"
    And the mapped SmoothLingua production phrase should contain its seven original inline fields

    Examples:
      | mode     | lang | done   | redo             | score                    | perfect    |
      | contents | en   | Done   | Redo             | 7 of 7 correct (100.00%) | Well done! |
      | panel    | ru   | Готово | Выполнить заново | Верно: 7 из 7 (100,00%)   | Отлично!   |

  @sl_d02
  Scenario Outline: Personal speaking requires fresh evidence and updates the latest accepted date without praise
    Given the following "courses" exist:
      | fullname      | shortname | format |
      | Speaking work | SPEAK     | topics |
    And the following "users" exist:
      | username | firstname | lastname |
      | wren     | Wren      | Wood     |
    And the following "course enrolments" exist:
      | user  | course | role    |
      | robin | SPEAK  | student |
      | wren  | SPEAK  | student |
    And the following SmoothLingua lesson "Speaking journal" is published in "SPEAK":
      | id      | parent | type     | title         |
      | journal |        | speaking | Journal entry |
    And I am on the "Speaking journal" "smoothlingua activity" page logged in as "robin"
    Then the SmoothLingua statistics should report "0" of 1 completed pages
    When I open the player speaking chat for "journal"
    Then speaking "Done" should be unavailable
    When I submit SmoothLingua speaking evidence "<kind>" named "First accepted speech"
    And I press speaking "Done"
    And I remember the speaking address as "journal history"
    And I return to the speaking player tab
    And I reload the page
    Then the SmoothLingua statistics should report "1" of 1 completed pages
    And I remember the first accepted SmoothLingua speaking dates
    And "[data-sl-work-perfect]" "css_element" should not exist
    When I open the player speaking chat for "journal"
    And I press speaking "Redo"
    Then speaking "Done" should be unavailable
    When I submit SmoothLingua speaking evidence "<kind>" named "Second accepted speech"
    And the next SmoothLingua speaking submission can receive a distinct date
    And I press speaking "Done"
    And I return to the speaking player tab
    And I reload the page
    Then the SmoothLingua statistics should report "1" of 1 completed pages
    And the SmoothLingua speaking dates should keep the original start and completion with a new latest submission
    And "[data-sl-work-perfect]" "css_element" should not exist
    When I log out
    And I log in as "wren"
    Then the speaking address "journal history" should deny access without revealing "First accepted speech"

    Examples:
      | kind |
      | text |
    @sl_requires_microphone
    Examples:
      | kind  |
      | voice |
