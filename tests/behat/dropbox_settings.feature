@quizaccess @quizaccess_tagproctoring
Feature: Configure Dropbox storage
  Background:
    Given the following config values are set as admin:
      | storage_backend | dropbox | quizaccess_tagproctoring |

  Scenario: Administrator sees Dropbox configuration
    Given I log in as "admin"
    When I navigate to "Plugins > Activity modules > Quiz > TAG Proctoring" in site administration
    Then I should see "Dropbox storage"
    And I should see "Not connected"
    And I should see "Redirect URI"
    And I should see "/mod/quiz/accessrule/tagproctoring/dropbox_callback.php"
    And the field "Dropbox folder" matches value "proctoring"
