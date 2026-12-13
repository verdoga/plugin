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
    And I open the mapped SmoothLingua production page
    And I open mapped SmoothLingua production work "owner"
    Then the mapped SmoothLingua production textarea should contain "original"
    And the mapped SmoothLingua production textarea should be editable without marks and contain "original"
    When I enter mapped SmoothLingua production answers "submitted"
    And I activate "Done" in mapped SmoothLingua production work "owner"
    Then mapped SmoothLingua production work "owner" should be completed
    And mapped SmoothLingua production work "owner" should have no score
    And the mapped SmoothLingua production textarea should be read-only without marks and contain "submitted"
    And the mapped SmoothLingua production node should have saved "0" of "0" checked units for "robin"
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
