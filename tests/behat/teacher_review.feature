@quizaccess @quizaccess_tagproctoring
Feature: Review proctored quiz attempts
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
    And the following config values are set as admin:
      | license_token | {"expires_at":4102444800} | quizaccess_tagproctoring |
    And the following "activities" exist:
      | activity | name | course | tagproctoring_enabled |
      | quiz | Quiz | C1 | 1 |
    And the following "question categories" exist:
      | contextlevel | reference | name           |
      | Course       | C1        | Test questions |
    And the following "questions" exist:
      | questioncategory | qtype     | name | questiontext   |
      | Test questions   | truefalse | TF1  | First question |
    And quiz "Quiz" contains the following questions:
      | question | page |
      | TF1      | 1    |
    And user "student1" has attempted "Quiz" with responses:
      | slot | response |
      | 1    | True     |
    And "student1" has a proctored attempt at "Quiz" with "5" tab switches and a three-part room scan

  @javascript
  Scenario: A teacher marks a session as valid
    Given I am on the "Quiz" "quiz activity" page logged in as "teacher1"
    And I follow "Proctoring Report"
    And I press "View Sessions"
    Then I should see "Teacher review"
    When I press "Mark as Valid"
    And I click on "Yes" "button" in the "Confirm" "dialogue"
    Then I should see "Valid (Clear Override)"

  @javascript
  Scenario: A teacher can jump to all three room scan parts
    Given I am on the "Quiz" "quiz activity" page logged in as "teacher1"
    And I follow "Proctoring Report"
    And I press "View Sessions"
    And I press "View Flags"
    Then I should see "Jump to:"
    And "Room 0:00" "button" should be visible
    And "Desk 0:10" "button" should be visible
    And "Under the desk 0:20" "button" should be visible

  @javascript
  Scenario: Grades reflects a teacher's valid override
    Given I am on the "Quiz" "mod_quiz > Grades report" page logged in as "teacher1"
    # Five tab switches score 30 (medium threshold 20, high 50): "Needs Review". The badge arrives by AJAX.
    And I wait until "Needs Review" "text" exists
    Then I should see "Needs Review" in the "Sam Student" "table_row"
    Given the proctoring attempt of "student1" at "Quiz" is marked valid
    When I reload the page
    And I wait until "Valid" "text" exists
    Then I should see "Valid" in the "Sam Student" "table_row"
    And I should not see "Needs Review" in the "Sam Student" "table_row"
