@quizaccess @quizaccess_tagproctoring @javascript
Feature: Each attempt keeps the status of its own room scan
  In order to trust the status of every attempt
  As a teacher
  I need a new room scan to leave the earlier attempts as they were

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
      | quiz     | Quiz | C1     | 1                     |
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
    And "student1" had a phone in the first room scan on "Quiz" and a clean scan for a second attempt

  Scenario: A clean scan for the second attempt does not clear the first attempt
    Given I am on the "Quiz" "quiz activity" page logged in as "teacher1"
    When I follow "Proctoring Report"
    Then I should see "1" in the "#tagrep-stat-review" "css_element"
    And I should see "1" in the "#tagrep-stat-valid" "css_element"
    And I press "View Sessions"
    And I should see "Needs Review" in the ".tagrep-session-card:nth-child(1) .tagrep-session-hd" "css_element"
    And I should see "Photos replaced by a later check" in the ".tagrep-session-card:nth-child(1)" "css_element"
    And I should see "Valid" in the ".tagrep-session-card:nth-child(2) .tagrep-session-hd" "css_element"

  Scenario: The identity verdict of the second attempt does not change the first attempt
    Given I am on the "Quiz" "quiz activity" page logged in as "teacher1"
    And I follow "Proctoring Report"
    And I press "View Sessions"
    When I click on "Not the same person" "button" in the ".tagrep-session-card:nth-child(2)" "css_element"
    Then I should see "Identity Failed" in the ".tagrep-session-card:nth-child(2)" "css_element"
    And I should not see "Identity Failed" in the ".tagrep-session-card:nth-child(1)" "css_element"
    And I reload the page
    And I press "View Sessions"
    And I should see "Identity Failed" in the ".tagrep-session-card:nth-child(2)" "css_element"
    And I should not see "Identity Failed" in the ".tagrep-session-card:nth-child(1)" "css_element"
