Feature: Finalisasi Rekam Medis dan Dokumen SOAP
  In order to legally close the patient's visit
  As a clinic doctor
  I want to sign off the medical record and print the SOAP document

  Background:
    Given I am logged in as a doctor
    And my patient has vital signs, a verified transcript, a verified SOAP draft, and a saved follow-up

  Scenario: Finalize the Medical Record
    When I check "Saya bertanggung jawab atas isi rekam medis ini."
    And I press "Finalisasi" and confirm
    Then I should see the message "Rekam medis berhasil disetujui dan difinalisasi."
    And the visit status should be "Final"
    And the queue status should be "Selesai"
    And all stages should be read-only

  Scenario: Failed Finalization Without the Statement
    When I press "Finalisasi" without checking the statement
    Then I should see the message "Anda wajib mencentang pernyataan persetujuan dan verifikasi sebelum memfinalisasi rekam medis."

  Scenario: Failed Finalization Before Follow-up Is Saved
    Given the follow-up has not been saved
    When I check the statement and press "Finalisasi"
    Then I should see the message "Tindak lanjut medis (resep / rujukan laboratorium / selesai tanpa tindakan) wajib disimpan terlebih dahulu."

  Scenario: Preview the SOAP Document
    Given the medical record has been finalized
    When I press "Pratinjau SOAP (PDF)"
    Then I should see the hospital name "RS Universitas Airlangga (RSUA)"
    And I should see the patient's name and medical record number
    And I should see the blood pressure "120/80"
    And I should see the Assessment text and the ICD-10 code "J02.9"
    And I should see the doctor's No. SIP

  Scenario: Nurse Cannot Cancel a Finalized Patient
    Given the medical record has been finalized
    When the nurse tries to cancel the patient registration
    Then the nurse should see the message "Registrasi pasien tidak dapat dibatalkan karena riwayat pemeriksaan dokter telah selesai."

  Scenario: Failed Finalization Before SOAP Is Verified
    Given the SOAP draft has not been verified
    When I check the statement and press "Finalisasi"
    Then I should see the message "Draf SOAP wajib diverifikasi oleh dokter terlebih dahulu sebelum finalisasi."
    And the medical record should not be final

  Scenario: Finalization Cannot Be Repeated
    Given the medical record has been finalized
    When I send the finalization again
    Then I should see the message "Rekam medis ini sudah difinalisasi."
    And the finalization time should not change

  Scenario: SOAP Preview Before Finalization
    Given the medical record has not been finalized
    When I open "/dokter/kunjungan/{id}/soap/preview"
    Then I should be redirected to the finalization section of the medical record page
    And I should see the message "Pratinjau SOAP hanya tersedia setelah rekam medis berhasil disetujui dan difinalisasi."
