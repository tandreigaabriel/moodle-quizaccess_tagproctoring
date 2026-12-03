@quizaccess @quizaccess_tagproctoring
Feature: Object storage (S3) connection test
  In order to know whether proctoring media can be stored in the bucket
  As an administrator
  I need a button that tests the saved S3 settings

  Background:
    Given the following config values are set as admin:
      | license_token | {"expires_at":4102444800} | quizaccess_tagproctoring |

  Scenario: The test explains which S3 settings are still missing
    Given the following config values are set as admin:
      | config      | value                  | plugin                   |
      | s3_endpoint | https://s3.example.com | quizaccess_tagproctoring |
      | s3_bucket   | proctoring-test        | quizaccess_tagproctoring |
    And I log in as "admin"
    And I navigate to "Plugins > Activity modules > Quiz > TAG Proctoring" in site administration
    When I follow "Test S3 connection"
    Then I should see "S3 connection test"
    And I should see "The S3 settings are incomplete. Fill in and save: Access key ID, Secret access key"
    And I should see "proctoring-test"
    And I follow "Back to settings"
    And I should see "Object storage (S3)"
