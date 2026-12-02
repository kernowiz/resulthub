-- ResultHub demo data: 20,000 fictional students x 5 subjects = 100,000 mark rows
-- Run from the web EC2:  mysql -h <RDS-ENDPOINT> -u admin -p < schema.sql

CREATE DATABASE IF NOT EXISTS resultsdb;
USE resultsdb;

DROP TABLE IF EXISTS marks, students, subjects, digits;

CREATE TABLE students (
  reg_no    CHAR(10)    PRIMARY KEY,
  name      VARCHAR(60) NOT NULL,
  programme VARCHAR(40) NOT NULL,
  semester  TINYINT     NOT NULL
);

CREATE TABLE subjects (
  code CHAR(6)     PRIMARY KEY,
  name VARCHAR(50) NOT NULL
);

CREATE TABLE marks (
  id           INT AUTO_INCREMENT PRIMARY KEY,
  reg_no       CHAR(10) NOT NULL,
  subject_code CHAR(6)  NOT NULL,
  internal     TINYINT  NOT NULL,
  external     TINYINT  NOT NULL,
  INDEX idx_reg (reg_no)
);

INSERT INTO subjects VALUES
 ('ADS501','Cloud Computing'),
 ('ADS502','Deep Learning'),
 ('ADS503','Big Data Analytics'),
 ('ADS504','Natural Language Processing'),
 ('ADS505','Software Engineering');

-- helper table to generate numbers 1..20000 (portable, no recursive CTE needed)
CREATE TABLE digits (i TINYINT PRIMARY KEY);
INSERT INTO digits VALUES (0),(1),(2),(3),(4),(5),(6),(7),(8),(9);

INSERT INTO students (reg_no, name, programme, semester)
SELECT CONCAT('24ADS', LPAD(n, 5, '0')),
       CONCAT(ELT(1 + (n MOD 20), 'Aarav','Diya','Rohan','Ananya','Vihaan','Ishita','Arjun','Meera','Kabir','Sneha',
                                  'Aditya','Nithya','Rahul','Kavya','Siddharth','Pooja','Nikhil','Riya','Varun','Shreya'),
              ' ',
              ELT(1 + ((n DIV 20) MOD 15), 'Sharma','Rao','Iyer','Nair','Reddy','Menon','Gupta','Kulkarni',
                                           'Shetty','Patel','Joseph','Das','Hegde','Pillai','Verma')),
       ELT(1 + (n MOD 3), 'B.Tech AI & Data Science', 'B.Tech Computer Science', 'B.Tech Electronics'),
       5
FROM (SELECT a.i + 10*b.i + 100*c.i + 1000*d.i + 10000*e.i + 1 AS n
        FROM digits a, digits b, digits c, digits d, digits e) t
WHERE n <= 20000;

INSERT INTO marks (reg_no, subject_code, internal, external)
SELECT s.reg_no, sub.code, 12 + FLOOR(RAND() * 19), 20 + FLOOR(RAND() * 51)
FROM students s CROSS JOIN subjects sub;

DROP TABLE digits;

SELECT COUNT(*) AS students FROM students;
SELECT COUNT(*) AS mark_rows FROM marks;
