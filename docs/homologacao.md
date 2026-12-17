# Homologação da NF-e no Ocular

O detalhe da venda tem um cartão **Homologação da NF-e na SEFAZ**, disponível para proprietário e gerente. O fluxo assina e transmite NF-e modelo 55 exclusivamente em homologação (`tpAmb=2`) pela SVRS, que atende o Pará e as demais UFs indicadas na [relação oficial](https://www.nfe.fazenda.gov.br/Portal/webServices.aspx?AspxAutoDetectCookieSupport=1). Confira a autorizadora antes de ativar. A simulação local continua disponível no cartão separado.

## Venda piloto

- Uma ótica vinculada por instalação. Use os dados reais do estabelecimento e um A1 com o mesmo CNPJ cadastrado na ótica.
- Use uma venda concluída, presencial, dentro da mesma UF para consumidor final não contribuinte. Selecione um único item de revenda com CRT 1, CFOP 5102 e CSOSN 102. O cenário assume retirada na loja, sem frete, e pagamento integral à vista em dinheiro, com a baixa registrada e a soma exatamente igual ao total da venda. Use um cadastro de destinatário de teste conforme as regras da autorizadora.
- Na tela, informe a natureza da operação, o GTIN (ou `SEM GTIN` se o produto não tiver), os CST de PIS e COFINS compatíveis com o grupo sem destaque e, quando aplicáveis, os dados de IBS/CBS no grupo do Simples Nacional. Use os códigos, alíquotas e valores confirmados pela contabilidade. O Ocular monta os grupos do cenário piloto e não calcula o enquadramento fiscal.
- Separe uma série e um número inicial livres no ambiente de homologação da autorizadora. A numeração desse fluxo é independente da simulação local. Após reservar o primeiro número, o banco controla os seguintes. Alterar o número inicial no arquivo de configuração não reinicia uma série já usada.

## Ativação após obter o A1 e a habilitação

1. Confirme com a SEFAZ da UF que o estabelecimento está habilitado para testar NF-e modelo 55. Separe o certificado A1 (PFX ou P12), com os certificados intermediários no próprio arquivo, e o PEM das raízes ICP-Brasil verificadas na [fonte oficial do ITI](https://www.gov.br/iti/pt-br/assuntos/repositorio/repositorio-ac-raiz).
2. Coloque os arquivos em `secrets/`. Esse diretório é ignorado pelo Git. Restrinja a leitura ao operador e ao usuário do processo da API. Grave a senha em seu próprio arquivo de texto, separado do PFX. Copie `compose.homologacao.example.yaml` para `compose.homologacao.yaml`.
3. Na configuração local, defina os dados abaixo. Substitua os valores de exemplo pela ótica, pela série e pelo número reservados. Mantenha a habilitação em `0` até a confirmação da SEFAZ.

~~~dotenv
NFE_HOMOLOGATION_ENABLED=0
NFE_HOMOLOGATION_COMPANY_ID=123
NFE_HOMOLOGATION_SERIES=123
NFE_HOMOLOGATION_FIRST_NUMBER=1
NFE_HOMOLOGATION_PFX_PATH=/run/secrets/nfe-a1.pfx
NFE_HOMOLOGATION_PASSWORD_FILE=/run/secrets/nfe-a1-password
NFE_HOMOLOGATION_ICP_ROOTS_FILE=/run/secrets/icp-brasil-roots.pem
~~~

4. Confira o esquema vigente no [Portal da NF-e](https://www.nfe.fazenda.gov.br/PORTal/listaConteudo.aspx?AspxAutoDetectCookieSupport=1&tipoConteudo=BMPFMBoln3w%3D). O repositório inclui o PL_010h v1.03. Para usar um pacote oficial mais recente, copie todo o diretório de XSDs para `secrets/nfe-schema/`, habilite a montagem indicada no Compose e defina `NFE_HOMOLOGATION_XSD_PATH=/run/secrets/nfe-schema/nfe_v4.00.xsd`.
5. Com a autorização de teste confirmada, defina `NFE_HOMOLOGATION_ENABLED=1` e recrie a API:

~~~sh
docker compose -f compose.yaml -f compose.homologacao.yaml up -d --build api
~~~

## Envio, consulta e recuperação

- Ao clicar em **Transmitir em homologação**, o Ocular valida o XML assinado, reserva a numeração e grava o XML e a chave antes do envio. O retorno da SEFAZ fica no detalhe da venda e na auditoria. Se autorizado, o XML com o protocolo pode ser baixado.
- Se o retorno se perder, use **Consultar SEFAZ**. O sistema consulta pelo recibo, quando existe, ou pela chave. Depois da confirmação de chave não encontrada, o botão de reenvio reutiliza o mesmo XML, chave e número. Um retorno de duplicidade mantém a operação pendente para conferência da numeração. Uma rejeição confirmada permite preparar uma nova tentativa. Uma autorização impede outro envio para a mesma venda.
- A API usa `GET fiscal_homologation&sale_id=ID` para conferir o estado e `POST fiscal_homologation` com `sale_id`, `document_id` (nulo no primeiro envio) e `action` igual a `authorize`, `consult` ou `resend`. O download exige a mesma ótica e a mesma venda.

## Teste local com respostas controladas

Com a transmissão desabilitada, use um banco descartável para testar a integração com certificado gerado no teste e respostas controladas:

~~~sh
docker compose -p ocular-nfe-local up -d --build db api
docker compose -p ocular-nfe-local exec -T api php < tests/nfe_homologation_local.php
~~~

O teste confere assinatura, XSD, consulta após perda de resposta, reenvio com a mesma chave e gravação do protocolo. A autorização pela SEFAZ é confirmada no piloto, com A1 válido e emitente habilitado.

Referências técnicas: [Manual de Orientação do Contribuinte](https://moc.sped.fazenda.pr.gov.br/NFe_NFCe/VisaoGeral.html), [serviços da SVRS](https://dfe-portal.svrs.rs.gov.br/Nfe/Servicos) e [notas técnicas vigentes](https://www.nfe.fazenda.gov.br/PORTAL/listaConteudo.aspx?AspxAutoDetectCookieSupport=1&tipoConteudo=04BIflQt1aY%3D).
