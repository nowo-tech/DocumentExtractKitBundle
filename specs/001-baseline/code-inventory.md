# Code inventory — 001 baseline

Every production file under `src/` mapped to the functional requirements of [spec.md](spec.md). Keep it in step with `src/` in every pull request (files added, moved or removed).

**Last audited:** 2026-12-30 (0.2.2: the three-way match, purchase order and delivery note, card masking, PNG check and auto-approval build warning files added; earlier: 2026-12-20, 0.2.0 slices S6 auto-approval and S7 HEIC conversion added; earlier: the full REQ audit of 2026-12-17).

| File (under `src/`) | Requirements |
|---|---|
| `Application/ApiDocumentPresenter.php` | FR-API-001 |
| `Application/Auditor.php` | FR-AUDIT-001 |
| `Application/AutoApproval.php` | FR-AUTO-001 |
| `Application/Claim.php` | FR-PIPE-001 |
| `Application/ClaimLostException.php` | FR-PIPE-001 |
| `Application/DocumentTypeRegistry.php` | FR-TYPE-001 |
| `Application/EngineRegistry.php` | FR-ENGINE-001 |
| `Application/ErasureResult.php` | FR-GDPR-001 |
| `Application/ExportService.php` | FR-EXPORT-001 |
| `Application/ExtractionChanges.php` | FR-PIPE-001 |
| `Application/ExtractionPipeline.php` | FR-PIPE-001 |
| `Application/ExtractionQueries.php` | FR-PIPE-001, FR-API-001 |
| `Application/ExtractionReader.php` | FR-READ-001 |
| `Application/IntakeOutcome.php` | FR-INTAKE-002, FR-API-001 |
| `Application/IntakeRequest.php` | FR-INTAKE-001 |
| `Application/IntakeService.php` | FR-INTAKE-001, FR-INTAKE-002 |
| `Application/Maintenance.php` | FR-MAINT-001 |
| `Application/MediaTypes.php` | FR-INTAKE-001 |
| `Application/PartyMatcher.php` | FR-PARTY-001 |
| `Application/PersonalData.php` | FR-GDPR-001 |
| `Application/ReviewService.php` | FR-REVIEW-001, FR-SUBJ-001 |
| `Application/Settings.php` | FR-SET-001 |
| `Application/SettingsCatalog.php` | FR-SET-001 |
| `Application/ThreeWayMatcher.php` | FR-TWM-001 |
| `Bridge/Anthropic/AnthropicClientFactory.php` | FR-ENGINE-004 |
| `Bridge/Anthropic/AnthropicExtractor.php` | FR-ENGINE-004 |
| `Bridge/Anthropic/AnthropicTransport.php` | FR-ENGINE-004 |
| `Bridge/AuditKit/AuditKitAuditSink.php` | FR-AUDIT-001 |
| `Bridge/Http/RemoteAnswer.php` | FR-ENGINE-004, FR-ENGINE-005 |
| `Bridge/Http/RemoteCall.php` | FR-ENGINE-004, FR-ENGINE-005 |
| `Bridge/Messenger/MessengerExtractionQueue.php` | FR-QUEUE-001 |
| `Bridge/Messenger/ProcessExtraction.php` | FR-QUEUE-001 |
| `Bridge/Messenger/ProcessExtractionHandler.php` | FR-QUEUE-001 |
| `Bridge/OpenAiCompatible/OpenAiCompatibleClient.php` | FR-ENGINE-005 |
| `Bridge/OpenAiCompatible/OpenAiCompatibleExtractor.php` | FR-ENGINE-005 |
| `Bridge/RuntimeSetting/RuntimeSettingConfigProvider.php` | FR-SET-001 |
| `Domain/Audit/AuditEntry.php` | FR-AUDIT-001 |
| `Domain/Document/BankStatement.php` | FR-TYPE-001 |
| `Domain/Document/CardMovement.php` | FR-TYPE-001 |
| `Domain/Document/CardStatement.php` | FR-TYPE-001 |
| `Domain/Document/DeliveryLine.php` | FR-TYPE-002 |
| `Domain/Document/DeliveryNote.php` | FR-TYPE-002 |
| `Domain/Document/Invoice.php` | FR-TYPE-001 |
| `Domain/Document/InvoiceLine.php` | FR-TYPE-001 |
| `Domain/Document/Movement.php` | FR-TYPE-001 |
| `Domain/Document/OrderLine.php` | FR-TYPE-002 |
| `Domain/Document/Party.php` | FR-TYPE-001 |
| `Domain/Document/PartyKeys.php` | FR-PARTY-001, FR-GDPR-001 |
| `Domain/Document/PurchaseOrder.php` | FR-TYPE-002 |
| `Domain/Document/Receipt.php` | FR-TYPE-001 |
| `Domain/Document/TaxLine.php` | FR-TYPE-001 |
| `Domain/Document/TransferReceipt.php` | FR-TYPE-001 |
| `Domain/Document/UtilityBill.php` | FR-TYPE-001 |
| `Domain/Event/DocumentApproved.php` | FR-EVT-001 |
| `Domain/Event/DocumentCorrected.php` | FR-EVT-001, FR-REVIEW-001 |
| `Domain/Event/DocumentReopened.php` | FR-EVT-001, FR-AUTO-001 |
| `Domain/Event/DocumentErased.php` | FR-EVT-001 |
| `Domain/Event/DocumentExtracted.php` | FR-EVT-001 |
| `Domain/Event/DocumentRejected.php` | FR-EVT-001 |
| `Domain/Event/ExtractionUsageRecorded.php` | FR-EVT-001 |
| `Domain/Exception/AccessDeniedException.php` | FR-ERR-001 |
| `Domain/Exception/DocumentExtractKitException.php` | FR-ERR-001 |
| `Domain/Exception/EngineBudgetExceededException.php` | FR-BUDGET-001, FR-ERR-001 |
| `Domain/Exception/EngineDeclinedException.php` | FR-ERR-001 |
| `Domain/Exception/EngineFailedException.php` | FR-ERR-001 |
| `Domain/Exception/ExportRefusedException.php` | FR-ERR-001 |
| `Domain/Exception/ExtractionNotFoundException.php` | FR-ERR-001 |
| `Domain/Exception/IntakeRefusedException.php` | FR-ERR-001 |
| `Domain/Exception/InvalidReviewDataException.php` | FR-ERR-001 |
| `Domain/Exception/StaleExtractionException.php` | FR-ERR-001, FR-REVIEW-001 |
| `Domain/Extraction/AbstractDocumentExtractor.php` | FR-ENGINE-001 |
| `Domain/Extraction/EngineCandidate.php` | FR-ENGINE-001 |
| `Domain/Extraction/EngineUsage.php` | FR-ENGINE-001 |
| `Domain/Extraction/ExtractionInput.php` | FR-ENGINE-001 |
| `Domain/Extraction/ExtractionResult.php` | FR-ENGINE-001 |
| `Domain/Model/ActorId.php` | FR-TENANT-001 |
| `Domain/Model/ApprovedDocument.php` | FR-TENANT-001 |
| `Domain/Model/DocumentId.php` | FR-TENANT-001 |
| `Domain/Model/ExactText.php` | FR-TENANT-001 |
| `Domain/Model/Extraction.php` | FR-TENANT-001 |
| `Domain/Model/ExtractionStatus.php` | FR-TENANT-001 |
| `Domain/Model/ListCursor.php` | FR-API-001 |
| `Domain/Model/MatchDecision.php` | FR-TWM-002 |
| `Domain/Model/PartyMatch.php` | FR-PARTY-001 |
| `Domain/Model/SourceFile.php` | FR-TENANT-001 |
| `Domain/Model/SubjectRef.php` | FR-SUBJ-001 |
| `Domain/Model/TenantId.php` | FR-TENANT-001 |
| `Domain/Model/ThreeWayMatch.php` | FR-TWM-001, FR-TWM-002 |
| `Domain/Port/AbstractTenantPolicy.php` | FR-AUTO-001, FR-ENGINE-001 |
| `Domain/Port/AccessCheckerInterface.php` | FR-ACCESS-001 |
| `Domain/Port/ActorResolverInterface.php` | FR-ENGINE-001 |
| `Domain/Port/AutoApprovalSettingsInterface.php` | FR-AUTO-001, FR-SET-001 |
| `Domain/Port/BudgetDecision.php` | FR-BUDGET-001 |
| `Domain/Port/BudgetRequest.php` | FR-BUDGET-001 |
| `Domain/Port/DocumentAction.php` | FR-ACCESS-001 |
| `Domain/Port/DocumentExtractAuditSinkInterface.php` | FR-AUDIT-001 |
| `Domain/Port/DocumentExtractKitConfigProviderInterface.php` | FR-ENGINE-001 |
| `Domain/Port/DocumentExtractorInterface.php` | FR-ENGINE-001 |
| `Domain/Port/EngineKind.php` | FR-ENGINE-001 |
| `Domain/Port/ExportFormatterInterface.php` | FR-EXPORT-001 |
| `Domain/Port/ExportOptions.php` | FR-ENGINE-001 |
| `Domain/Port/ExtractionBudgetGuardInterface.php` | FR-BUDGET-001 |
| `Domain/Port/ExtractionQueueInterface.php` | FR-ENGINE-001 |
| `Domain/Port/ExtractionReaderInterface.php` | FR-READ-001 |
| `Domain/Port/ExtractionStoreInterface.php` | FR-ENGINE-001 |
| `Domain/Port/IdGeneratorInterface.php` | FR-ENGINE-001 |
| `Domain/Port/ImageConverterInterface.php` | FR-ENGINE-006 |
| `Domain/Port/MalwareScannerInterface.php` | FR-SCAN-001 |
| `Domain/Port/OpenAiCompatibleSettingsInterface.php` | FR-ENGINE-005, FR-SET-001 |
| `Domain/Port/PartyResolverInterface.php` | FR-PARTY-001 |
| `Domain/Port/PayloadCipherInterface.php` | FR-CIPHER-001 |
| `Domain/Port/PdfFacts.php` | FR-INTAKE-001, FR-ENGINE-003 |
| `Domain/Port/PdfInspectorInterface.php` | FR-INTAKE-001, FR-ENGINE-003 |
| `Domain/Port/PdfPageRendererInterface.php` | FR-ENGINE-005 |
| `Domain/Port/PdfCopyFailure.php` | FR-ENGINE-003 |
| `Domain/Port/PdfPageCopierInterface.php` | FR-ENGINE-003 |
| `Domain/Port/ScanVerdict.php` | FR-SCAN-001 |
| `Domain/Port/ScratchFilesInterface.php` | FR-STORE-001 |
| `Domain/Port/SourceFileStoreInterface.php` | FR-STORE-001 |
| `Domain/Port/SubjectAccessInterface.php` | FR-SUBJ-001 |
| `Domain/Port/TenantPolicyInterface.php` | FR-ENGINE-001 |
| `Domain/Port/TenantResolverInterface.php` | FR-ENGINE-001 |
| `Domain/Port/ThreeWayMatchStoreInterface.php` | FR-TWM-003 |
| `Domain/Port/WriteRunnerInterface.php` | FR-CONC-001 |
| `Domain/Support/Coerce.php` | FR-VALID-001 |
| `Domain/Support/Decimal.php` | FR-VALID-001 |
| `Domain/Support/PanMasker.php` | FR-VALID-001, FR-GDPR-001 |
| `Domain/Support/PngImage.php` | FR-ENGINE-006 |
| `Domain/Type/AbstractDocumentType.php` | FR-TYPE-001 |
| `Domain/Type/BankStatementType.php` | FR-TYPE-001 |
| `Domain/Type/CardStatementType.php` | FR-TYPE-001 |
| `Domain/Type/DeliveryNoteType.php` | FR-TYPE-002 |
| `Domain/Type/DocumentTypeInterface.php` | FR-TYPE-001 |
| `Domain/Type/InvoiceType.php` | FR-TYPE-001 |
| `Domain/Type/PurchaseOrderType.php` | FR-TYPE-002 |
| `Domain/Type/ReceiptType.php` | FR-TYPE-001 |
| `Domain/Type/Schema.php` | FR-TYPE-001 |
| `Domain/Type/SchemaConformance.php` | FR-ENGINE-005, FR-TYPE-001 |
| `Domain/Type/TransferReceiptType.php` | FR-TYPE-001 |
| `Domain/Type/UtilityBillType.php` | FR-TYPE-001 |
| `Domain/Validation/BicValidator.php` | FR-VALID-001 |
| `Domain/Validation/CupsValidator.php` | FR-VALID-001 |
| `Domain/Validation/IbanValidator.php` | FR-VALID-001 |
| `Domain/Validation/Issue.php` | FR-VALID-001 |
| `Domain/Validation/Severity.php` | FR-VALID-001 |
| `Domain/Validation/TaxIdValidator.php` | FR-VALID-001 |
| `Domain/Validation/ValidationReport.php` | FR-VALID-001 |
| `Infrastructure/Config/ConfiguredConfigProvider.php` | FR-SET-001 |
| `Infrastructure/Dbal/ConnectionOnlyRegistry.php` | FR-CONC-001 |
| `Infrastructure/Dbal/DbalBudgetGuard.php` | FR-BUDGET-001, FR-CONC-001 |
| `Infrastructure/Dbal/DbalCardMasker.php` | FR-MASK-001 |
| `Infrastructure/Dbal/DbalExtractionStore.php` | FR-CONC-001, FR-INTAKE-002 |
| `Infrastructure/Dbal/DbalSql.php` | FR-CONC-001 |
| `Infrastructure/Dbal/DbalThreeWayMatchStore.php` | FR-TWM-003 |
| `Infrastructure/Dbal/DbalWriteRunner.php` | FR-CONC-001 |
| `Infrastructure/Dbal/ExtractionRowMapper.php` | FR-CIPHER-001, FR-CONC-001 |
| `Infrastructure/Dbal/TableNames.php` | FR-CONC-001 |
| `Infrastructure/Dbal/UnreadablePayloadException.php` | FR-CIPHER-001 |
| `Infrastructure/Doctrine/Entity/DocumentExtractUsage.php` | FR-PERSIST-001 |
| `Infrastructure/Doctrine/Entity/DocumentExtraction.php` | FR-PERSIST-001 |
| `Infrastructure/Doctrine/Entity/DocumentExtractionLine.php` | FR-PERSIST-001 |
| `Infrastructure/Doctrine/Entity/DocumentExtractionMatch.php` | FR-TWM-003, FR-PERSIST-001 |
| `Infrastructure/Doctrine/Entity/DocumentExtractionMovement.php` | FR-PERSIST-001 |
| `Infrastructure/Doctrine/Entity/DocumentExtractionOrderKey.php` | FR-TWM-003, FR-PERSIST-001 |
| `Infrastructure/Doctrine/Entity/DocumentExtractionPartyKey.php` | FR-PERSIST-001 |
| `Infrastructure/Doctrine/Entity/DocumentExtractionSubject.php` | FR-PERSIST-001 |
| `Infrastructure/Doctrine/SchemaMetadataListener.php` | FR-PERSIST-001 |
| `Infrastructure/Engine/AbstractBankFileParser.php` | FR-ENGINE-002 |
| `Infrastructure/Engine/Camt053Parser.php` | FR-ENGINE-002 |
| `Infrastructure/Engine/CsvMapping.php` | FR-ENGINE-002 |
| `Infrastructure/Engine/CsvStatementParser.php` | FR-ENGINE-002 |
| `Infrastructure/Engine/HeifConverter.php` | FR-ENGINE-006 |
| `Infrastructure/Engine/Norma43Parser.php` | FR-ENGINE-002 |
| `Infrastructure/Engine/OfxParser.php` | FR-ENGINE-002 |
| `Infrastructure/Engine/PdfInfoInspector.php` | FR-INTAKE-001, FR-ENGINE-003 |
| `Infrastructure/Engine/PopplerPageCopier.php` | FR-ENGINE-003 |
| `Infrastructure/Engine/PopplerPageRenderer.php` | FR-ENGINE-005 |
| `Infrastructure/Engine/PdfTextEngine.php` | FR-ENGINE-003 |
| `Infrastructure/Engine/TesseractEngine.php` | FR-ENGINE-003 |
| `Infrastructure/Export/CsvExportFormatter.php` | FR-EXPORT-001 |
| `Infrastructure/Export/JsonExportFormatter.php` | FR-EXPORT-001 |
| `Infrastructure/Process/CommandResult.php` | FR-ENGINE-003 |
| `Infrastructure/Process/CommandRunnerInterface.php` | FR-ENGINE-003 |
| `Infrastructure/Process/SymfonyCommandRunner.php` | FR-ENGINE-003 |
| `Infrastructure/Scanner/ClamdScanner.php` | FR-SCAN-001 |
| `Infrastructure/Storage/FilesystemSourceStore.php` | FR-STORE-001 |
| `Infrastructure/Support/ConfiguredTenantPolicy.php` | FR-ENGINE-001 |
| `Infrastructure/Support/NullPartyResolver.php` | FR-ENGINE-001 |
| `Infrastructure/Support/OpenSubjectAccess.php` | FR-ENGINE-001 |
| `Infrastructure/Support/PsrLogAuditSink.php` | FR-AUDIT-001 |
| `Infrastructure/Support/ScratchJanitor.php` | FR-STORE-001 |
| `Infrastructure/Support/SynchronousQueue.php` | FR-QUEUE-001 |
| `Infrastructure/Support/TempFiles.php` | FR-STORE-001 |
| `Infrastructure/Support/UuidV7IdGenerator.php` | FR-ENGINE-001 |
| `Infrastructure/Symfony/Command/ConsoleValue.php` | FR-CLI-001 |
| `Infrastructure/Symfony/Command/EnginesCommand.php` | FR-CLI-001 |
| `Infrastructure/Symfony/Command/ExportCommand.php` | FR-CLI-001 |
| `Infrastructure/Symfony/Command/IntakeCommand.php` | FR-CLI-001 |
| `Infrastructure/Symfony/Command/MaintenanceCommand.php` | FR-CLI-001, FR-MAINT-001 |
| `Infrastructure/Symfony/Command/MaskCardsCommand.php` | FR-MASK-001, FR-CLI-001 |
| `Infrastructure/Symfony/Command/PersonalDataCommand.php` | FR-CLI-001, FR-GDPR-001 |
| `Infrastructure/Symfony/Command/ProcessCommand.php` | FR-CLI-001 |
| `Infrastructure/Symfony/Command/SettingsCommand.php` | FR-CLI-001, FR-SET-001 |
| `Infrastructure/Symfony/Command/TenantOption.php` | FR-CLI-001, FR-TENANT-001 |
| `Infrastructure/Symfony/Controller/ApiOptions.php` | FR-API-001 |
| `Infrastructure/Symfony/Controller/ApiProblem.php` | FR-API-001 |
| `Infrastructure/Symfony/Controller/DocumentExtractApiController.php` | FR-API-001 |
| `Infrastructure/Symfony/Controller/DocumentExtractController.php` | FR-UI-001 |
| `Infrastructure/Symfony/Controller/UiOptions.php` | FR-UI-001 |
| `Infrastructure/Symfony/DependencyInjection/Compiler/AuditSinkPass.php` | FR-AUDIT-001 |
| `Infrastructure/Symfony/DependencyInjection/Compiler/AutoApprovalEnginesPass.php` | FR-AUTO-001 |
| `Infrastructure/Symfony/DependencyInjection/Compiler/CsrfProtectionPass.php` | FR-UI-001 |
| `Infrastructure/Symfony/DependencyInjection/Compiler/RuntimeSettingsPass.php` | FR-CONFIG-001 |
| `Infrastructure/Symfony/DependencyInjection/ConfigurationTree.php` | FR-CONFIG-001 |
| `Infrastructure/Symfony/DependencyInjection/Requirement.php` | FR-CONFIG-001 |
| `Infrastructure/Symfony/DependencyInjection/ServiceDefinitions.php` | FR-CONFIG-001 |
| `Infrastructure/Symfony/Form/DecisionType.php` | FR-UI-001 |
| `Infrastructure/Symfony/Form/FormProfile.php` | FR-UI-001 |
| `Infrastructure/Symfony/Form/ReviewType.php` | FR-UI-001 |
| `Infrastructure/Symfony/Form/RowType.php` | FR-UI-001, FR-REVIEW-001 |
| `Infrastructure/Symfony/Form/UploadType.php` | FR-UI-001 |
| `Infrastructure/Symfony/Routing/DocumentExtractRouteLoader.php` | FR-UI-001, FR-API-001 |
| `Infrastructure/Symfony/Security/AllowAllAccessChecker.php` | FR-ACCESS-001 |
| `Infrastructure/Symfony/Security/DefaultTenantResolver.php` | FR-ACCESS-001, FR-TENANT-001 |
| `Infrastructure/Symfony/Security/DocumentExtractGuard.php` | FR-ACCESS-001 |
| `Infrastructure/Symfony/Security/RoleAccessChecker.php` | FR-ACCESS-001 |
| `Infrastructure/Symfony/Security/SecurityActorResolver.php` | FR-ACCESS-001 |
| `NowoDocumentExtractKitBundle.php` | FR-PERSIST-001 |
| `Resources/translations/NowoDocumentExtractKitBundle.ca.yaml` | FR-UI-001 |
| `Resources/translations/NowoDocumentExtractKitBundle.de.yaml` | FR-UI-001 |
| `Resources/translations/NowoDocumentExtractKitBundle.en.yaml` | FR-UI-001 |
| `Resources/translations/NowoDocumentExtractKitBundle.es.yaml` | FR-UI-001 |
| `Resources/translations/NowoDocumentExtractKitBundle.eu.yaml` | FR-UI-001 |
| `Resources/translations/NowoDocumentExtractKitBundle.fr.yaml` | FR-UI-001 |
| `Resources/translations/NowoDocumentExtractKitBundle.gl.yaml` | FR-UI-001 |
| `Resources/translations/NowoDocumentExtractKitBundle.it.yaml` | FR-UI-001 |
| `Resources/translations/NowoDocumentExtractKitBundle.nl.yaml` | FR-UI-001 |
| `Resources/translations/NowoDocumentExtractKitBundle.pt.yaml` | FR-UI-001 |
| `Resources/views/_row_fragment.html.twig` | FR-UI-001 |
| `Resources/views/_row_summary.html.twig` | FR-UI-001 |
| `Resources/views/_upload_fragment.html.twig` | FR-UI-001 |
| `Resources/views/index.html.twig` | FR-UI-001 |
| `Resources/views/message.html.twig` | FR-UI-001 |
| `Resources/views/row.html.twig` | FR-UI-001 |
| `Resources/views/show.html.twig` | FR-UI-001 |
| `Resources/views/upload.html.twig` | FR-UI-001 |

**Total production sources: 246**
