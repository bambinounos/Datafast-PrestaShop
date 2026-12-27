<?php

namespace datafast\payment\model;

class CustomerInfo
{
    public const identificationDocType = 'IDCARD';

    private $givenName;
    private $middleName;
    private $surname;
    private $ip;
    private $merchantCustomerId;
    private $merchantTransactionId;
    private $email;
    private $identificationDocId;
    private $identificationDocType;
    private $phoneNumber;
    private $shippingAddress;
    private $shippingCity;
    private $shippingPostCode;
    private $billingAddress;
    private $billingCity;
    private $country;
    private $billingCountry;
    private $billingPostCode;

    /**
     * Mantiene firma retrocompatible en los primeros 14 argumentos y extiende
     * tipo de documento y ciudades/código postal de envío y facturación.
     */
    public function __construct(
        $givenName,
        $middleName,
        $surname,
        $ip,
        $merchantCustomerId,
        $merchantTransactionId,
        $email,
        $identificationDocId,
        $phoneNumber,
        $shippingAddress,
        $country,
        $billingAddress,
        $billingCountry,
        $billingPostCode,
        string $identificationDocType = self::identificationDocType,
        string $billingCity = '',
        string $shippingCity = '',
        string $shippingPostCode = '000000'
    ) {
        $this->givenName = $givenName;
        $this->middleName = $middleName;
        $this->surname = $surname;
        $this->ip = $ip;
        $this->merchantCustomerId = $merchantCustomerId;
        $this->merchantTransactionId = $merchantTransactionId;
        $this->email = $email;
        $this->identificationDocId = $identificationDocId;
        $this->phoneNumber = $phoneNumber;
        $this->shippingAddress = $shippingAddress;
        $this->billingAddress = $billingAddress;
        $this->country = $country;
        $this->billingCountry = $billingCountry;
        $this->billingPostCode = $billingPostCode;
        $this->identificationDocType = $identificationDocType !== '' ? $identificationDocType : self::identificationDocType;
        $this->billingCity = $billingCity;
        $this->shippingCity = $shippingCity;
        $this->shippingPostCode = $shippingPostCode !== '' ? $shippingPostCode : '000000';
    }

    public function getGivenName()
    {
        return $this->givenName;
    }

    public function setGivenName($givenName): void
    {
        $this->givenName = $givenName;
    }

    public function getMiddleName()
    {
        return $this->middleName;
    }

    public function setMiddleName($middleName): void
    {
        $this->middleName = $middleName;
    }

    public function getSurname()
    {
        return $this->surname;
    }

    public function setSurname($surname): void
    {
        $this->surname = $surname;
    }

    public function getIp()
    {
        return $this->ip;
    }

    public function setIp($ip): void
    {
        $this->ip = $ip;
    }

    public function getMerchantCustomerId()
    {
        return $this->merchantCustomerId;
    }

    public function setMerchantCustomerId($merchantCustomerId): void
    {
        $this->merchantCustomerId = $merchantCustomerId;
    }

    public function getMerchantTransactionId()
    {
        return $this->merchantTransactionId;
    }

    public function setMerchantTransactionId($merchantTransactionId): void
    {
        $this->merchantTransactionId = $merchantTransactionId;
    }

    public function getEmail()
    {
        return $this->email;
    }

    public function setEmail($email): void
    {
        $this->email = $email;
    }

    public function getIdentificationDocId()
    {
        return $this->identificationDocId;
    }

    public function setIdentificationDocId($identificationDocId): void
    {
        $this->identificationDocId = $identificationDocId;
    }

    public function getIdentificationDocType(): string
    {
        return (string) ($this->identificationDocType ?: self::identificationDocType);
    }

    public function setIdentificationDocType(string $identificationDocType): void
    {
        $this->identificationDocType = $identificationDocType !== '' ? $identificationDocType : self::identificationDocType;
    }

    public function getPhoneNumber()
    {
        return $this->phoneNumber;
    }

    public function setPhoneNumber($phoneNumber): void
    {
        $this->phoneNumber = $phoneNumber;
    }

    public function getShippingAddress()
    {
        return $this->shippingAddress;
    }

    public function setShippingAddress($shippingAddress): void
    {
        $this->shippingAddress = $shippingAddress;
    }

    public function getShippingCity(): string
    {
        return (string) ($this->shippingCity ?? '');
    }

    public function setShippingCity(?string $shippingCity): void
    {
        $this->shippingCity = (string) ($shippingCity ?? '');
    }

    public function getShippingPostCode(): string
    {
        return (string) ($this->shippingPostCode ?: '000000');
    }

    public function setShippingPostCode(?string $shippingPostCode): void
    {
        $this->shippingPostCode = ($shippingPostCode !== null && $shippingPostCode !== '') ? $shippingPostCode : '000000';
    }

    public function getBillingAddress()
    {
        return $this->billingAddress;
    }

    public function setBillingAddress($billingAddress): void
    {
        $this->billingAddress = $billingAddress;
    }

    public function getBillingCity(): string
    {
        return (string) ($this->billingCity ?? '');
    }

    public function setBillingCity(?string $billingCity): void
    {
        $this->billingCity = (string) ($billingCity ?? '');
    }

    public function setBillingCountry($billingCountry): void
    {
        $this->billingCountry = $billingCountry;
    }

    public function getBillingCountry()
    {
        return $this->billingCountry;
    }

    public function setBillingPostCode($billingPostCode): void
    {
        $this->billingPostCode = $billingPostCode;
    }

    public function getBillingPostCode()
    {
        return $this->billingPostCode;
    }

    public function getCountry()
    {
        return $this->country;
    }

    public function setCountry($country): void
    {
        $this->country = $country;
    }
}
