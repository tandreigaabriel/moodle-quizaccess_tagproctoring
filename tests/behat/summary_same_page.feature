@quizaccess @quizaccess_tagproctoring @javascript
Feature: The attempt summary opens inside the exam page
  In order to share the screen only once
  As a student
  I need to see the summary and go back to the questions without a new page

  Background:
    Given the following config values are set as admin:
      | license_token | {"expires_at":4102444800} | quizaccess_tagproctoring |
    And the following "users" exist:
      | username | firstname | lastname | email                |
      | student1 | Sam       | Student  | student1@example.com |
    And the following "courses" exist:
      | fullname | shortname |
      | Course 1 | C1        |
    And the following "course enrolments" exist:
      | user     | course | role    |
      | student1 | C1     | student |
    And the following "activities" exist:
      | activity | name   | course | tagproctoring_enabled |
      | quiz     | Exam 1 | C1     | 1                     |
    And the following "question categories" exist:
      | contextlevel | reference | name           |
      | Course       | C1        | Test questions |
    And the following "questions" exist:
      | questioncategory | qtype     | name | questiontext   |
      | Test questions   | truefalse | TF1  | First question |
    And quiz "Exam 1" contains the following questions:
      | question | page |
      | TF1      | 1    |
    And user "student1" has started an attempt at quiz "Exam 1"

  Scenario: A student checks the summary, changes an answer and submits from the same page
    Given I log in as "student1"
    And I open the proctored attempt of "student1" on "Exam 1" with the screen shared
    And I click on "True" "radio" in the "First question" "question"
    When I press "Finish attempt ..."
    Then I should see "Summary of attempt"
    And I should see "Answer saved" in the "#tagproctoring-summary" "css_element"
    And I should not see "First question"
    And the proctored exam page should still be open
    When I press "Return to attempt"
    Then I should see "First question"
    And I should not see "Summary of attempt"
    And the proctored exam page should still be open
    When I click on "False" "radio" in the "First question" "question"
    And I press "Finish attempt ..."
    And I press "Submit all and finish"
    Then the open dialogue should be below the proctoring bar
    When I click on "Submit all and finish" "button" in the "Submit all your answers and finish?" "dialogue"
    Then I should see "Finished"
    And the answer of "student1" on "Exam 1" should be "False"
