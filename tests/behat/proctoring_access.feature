@quizaccess @quizaccess_tagproctoring
Feature: Proctoring access, report link and readiness wizard steps
  In order to proctor exams fairly
  As a teacher
  I need students to pass the readiness wizard while staff can review the report

  Background:
    Given the following "users" exist:
      | username | firstname | lastname | email                |
      | teacher1 | Terry     | Teacher  | teacher1@example.com |
      | student1 | Sam       | Student  | student1@example.com |
    And the following "courses" exist:
      | fullname | shortname |
      | Course 1 | C1        |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | teacher1 | C1     | editingteacher |
      | student1 | C1     | student        |
    And the following "question categories" exist:
      | contextlevel | reference | name           |
      | Course       | C1        | Test questions |
    And the following "questions" exist:
      | questioncategory | qtype     | name | questiontext   |
      | Test questions   | truefalse | TF1  | First question |
    And the following config values are set as admin:
      | license_token | {"expires_at":4102444800} | quizaccess_tagproctoring |

  Scenario: Only staff see the proctoring report link
    Given the following "activities" exist:
      | activity | name   | course | tagproctoring_enabled |
      | quiz     | Quiz 1 | C1     | 1                     |
    When I am on the "Quiz 1" "quiz activity" page logged in as "teacher1"
    Then I should see "Proctoring Report"
    And I log out
    And I am on the "Quiz 1" "quiz activity" page logged in as "student1"
    And I should not see "Proctoring Report"

  Scenario: A teacher opens the proctoring report of a quiz nobody has finished yet
    Given the following "activities" exist:
      | activity | name   | course | tagproctoring_enabled |
      | quiz     | Quiz 1 | C1     | 1                     |
    And I am on the "Quiz 1" "quiz activity" page logged in as "teacher1"
    When I follow "Proctoring Report"
    Then I should see "No completed attempts found for this quiz."

  Scenario: A quiz without proctoring shows no report link
    Given the following "activities" exist:
      | activity | name   | course | tagproctoring_enabled |
      | quiz     | Quiz 1 | C1     | 0                     |
    When I am on the "Quiz 1" "quiz activity" page logged in as "teacher1"
    Then I should not see "Proctoring Report"

  @javascript
  Scenario: Grammarly blocks the secure exam until its extension marker disappears
    Given the following "activities" exist:
      | activity | name   | course | tagproctoring_enabled |
      | quiz     | Quiz 1 | C1     | 1                     |
    And quiz "Quiz 1" contains the following questions:
      | question | page |
      | TF1      | 1    |
    And I am on the "Quiz 1" "quiz activity" page logged in as "student1"
    When I press "Attempt quiz"
    Then the Grammarly marker blocks the secure exam and its removal unblocks it

  @javascript
  Scenario: With the room scan switched off, the wizard goes from the rules straight to the selfie
    Given the following "activities" exist:
      | activity | name   | course | tagproctoring_enabled | tagproctoring_enableroomscan |
      | quiz     | Quiz 1 | C1     | 1                     | 0                            |
    And quiz "Quiz 1" contains the following questions:
      | question | page |
      | TF1      | 1    |
    And I am on the "Quiz 1" "quiz activity" page logged in as "student1"
    When I press "Attempt quiz"
    And I accept the proctoring exam rules
    Then I should see "Identity Selfie"
    And "Start room scan" "button" should not be visible

  Scenario: The quiz settings warn when the room scan is switched off for the whole site
    Given the following config values are set as admin:
      | config         | value | plugin                   |
      | enableroomscan | 0     | quizaccess_tagproctoring |
    And the following "activities" exist:
      | activity | name   | course | tagproctoring_enabled | tagproctoring_enableroomscan |
      | quiz     | Quiz 1 | C1     | 1                     | 1                            |
    When I am on the "Quiz 1" "quiz activity editing" page logged in as "teacher1"
    Then I should see "The room scan is switched off for the whole site"

  @javascript
  Scenario: With the room scan switched off for the whole site, no quiz asks for it
    Given the following config values are set as admin:
      | config         | value | plugin                   |
      | enableroomscan | 0     | quizaccess_tagproctoring |
    And the following "activities" exist:
      | activity | name   | course | tagproctoring_enabled | tagproctoring_enableroomscan |
      | quiz     | Quiz 1 | C1     | 1                     | 1                            |
    And quiz "Quiz 1" contains the following questions:
      | question | page |
      | TF1      | 1    |
    And I am on the "Quiz 1" "quiz activity" page logged in as "student1"
    When I press "Attempt quiz"
    And I accept the proctoring exam rules
    Then I should see "Identity Selfie"
    And "Start room scan" "button" should not be visible
