@quizaccess @quizaccess_tagproctoring
Feature: Configure proctoring limits
  As an administrator
  I need to inspect and change proctoring settings

  Background:
    Given the following config values are set as admin:
      | license_token | {"expires_at":4102444800} | quizaccess_tagproctoring |

  Scenario: Defaults, validation and persistence of settings
    Given I log in as "admin"
    And I navigate to "Plugins > Activity modules > Quiz > TAG Proctoring" in site administration
    Then the field "Score: multiple faces" matches value "40"
    And the field "Developer tools size threshold (pixels)" matches value "160"
    And the field "Frame cache ms" matches value "2000"
    And the field "Maximum image bytes" matches value "10485760"
    When I set the field "Frame cache ms" to "499"
    And I press "Save changes"
    Then I should see "Enter a number from 500 to 10000."
    When I set the field "Frame cache ms" to "2500"
    And I press "Save changes"
    And I navigate to "Plugins > Activity modules > Quiz > TAG Proctoring" in site administration
    Then the field "Frame cache ms" matches value "2500"
